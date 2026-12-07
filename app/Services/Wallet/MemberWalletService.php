<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Calls\CallService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Member-facing wallet posting for system events (purchases, call minutes, host earnings).
 *
 * Every posting runs in a transaction, locks the wallet row, and is idempotent on the
 * ledger's unique idempotency key: replaying the same key returns the original entry,
 * while reusing a key for a different operation is rejected.
 */
final class MemberWalletService
{
    public const COINS = 'coins';

    public const EARNINGS = 'earnings';

    private const UNIT_CODES = [self::COINS => 'COIN', self::EARNINGS => 'INR_PAISE'];

    public function coinWallet(User|int $user, bool $lock = false): WalletAccount
    {
        return $this->wallet($user, self::COINS, $lock);
    }

    public function earningsWallet(User|int $user, bool $lock = false): WalletAccount
    {
        return $this->wallet($user, self::EARNINGS, $lock);
    }

    /** Return the user's wallet for an asset, creating an empty active wallet when none exists. */
    public function wallet(User|int $user, string $assetType, bool $lock = false): WalletAccount
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $unitCode = self::UNIT_CODES[$assetType] ?? throw new InvalidArgumentException("Unsupported wallet asset [{$assetType}].");

        $query = fn () => WalletAccount::query()->where('user_id', $userId)->where('asset_type', $assetType);
        $existing = $lock ? $query()->lockForUpdate()->first() : $query()->first();
        if ($existing) {
            return $existing;
        }

        try {
            DB::transaction(fn () => WalletAccount::query()->create([
                'user_id' => $userId,
                'asset_type' => $assetType,
                'unit_code' => $unitCode,
                'is_active' => true,
            ]));
        } catch (QueryException $exception) {
            // A concurrent request created the wallet first; the unique (user_id, asset_type) index protects us.
            // Locking reads see the latest committed row; a plain read inside an outer transaction would use the
            // REPEATABLE READ snapshot (MySQL) and could miss the row that just made our insert fail.
            if ($query()->lockForUpdate()->first() === null) {
                throw $exception;
            }
        }

        return $query()->lockForUpdate()->firstOrFail();
    }

    public function balance(User|int $user, string $assetType = self::COINS): int
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;

        return (int) WalletAccount::query()->where('user_id', $userId)->where('asset_type', $assetType)
            ->where('is_active', true)->value('balance_units');
    }

    public function credit(WalletAccount $wallet, int $units, string $idempotencyKey, string $referenceType, string $referenceId, string $reason): WalletLedgerEntry
    {
        return $this->post($wallet, 'credit', $units, $idempotencyKey, $referenceType, $referenceId, $reason);
    }

    /** @throws InsufficientWalletBalance */
    public function debit(WalletAccount $wallet, int $units, string $idempotencyKey, string $referenceType, string $referenceId, string $reason): WalletLedgerEntry
    {
        return $this->post($wallet, 'debit', $units, $idempotencyKey, $referenceType, $referenceId, $reason);
    }

    /** @throws InsufficientWalletBalance */
    public function post(WalletAccount $wallet, string $direction, int $units, string $idempotencyKey, string $referenceType, string $referenceId, string $reason): WalletLedgerEntry
    {
        if (! in_array($direction, ['credit', 'debit'], true) || $units < 1 || $idempotencyKey === '' || strlen($idempotencyKey) > 100) {
            throw new InvalidArgumentException('Invalid wallet posting.');
        }

        try {
            return DB::transaction(function () use ($wallet, $direction, $units, $idempotencyKey, $referenceType, $referenceId, $reason): WalletLedgerEntry {
                $locked = WalletAccount::query()->lockForUpdate()->findOrFail($wallet->getKey());
                $existing = WalletLedgerEntry::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    $this->assertSameOperation($existing, $locked, $direction, $units);

                    return $existing;
                }

                if (! $locked->is_active) {
                    throw ValidationException::withMessages(['wallet' => __('errors.wallet.not_active')]);
                }

                $balance = (int) $locked->balance_units;
                if ($direction === 'debit' && $units > $balance) {
                    throw new InsufficientWalletBalance($units, $balance);
                }
                if ($direction === 'credit' && $balance > PHP_INT_MAX - $units) {
                    throw ValidationException::withMessages(['wallet' => __('errors.wallet.balance_out_of_range')]);
                }

                $next = $direction === 'credit' ? $balance + $units : $balance - $units;
                $locked->forceFill(['balance_units' => $next])->save();
                $wallet->setRawAttributes($locked->getAttributes(), true);

                // New coins may let an ongoing call fund its next minute: refresh it once this credit has committed.
                // Call-owned postings (minute refunds, gifts) happen inside the call's own transactions and are skipped.
                if ($direction === 'credit' && $locked->asset_type === self::COINS && ! str_starts_with($referenceType, 'call')) {
                    $userId = (int) $locked->user_id;
                    DB::afterCommit(static function () use ($userId): void {
                        app(CallService::class)->refreshCallsAfterCoinsAvailable($userId);
                    });
                }

                return WalletLedgerEntry::query()->create([
                    'wallet_account_id' => $locked->getKey(),
                    'direction' => $direction,
                    'units' => $units,
                    'balance_after' => $next,
                    'idempotency_key' => $idempotencyKey,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                    'reason' => $reason,
                ]);
            });
        } catch (QueryException $exception) {
            // Locking re-read: see the entry a concurrent transaction committed, even under REPEATABLE READ in an outer transaction.
            $existing = WalletLedgerEntry::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if (! $existing) {
                throw $exception;
            }
            $this->assertSameOperation($existing, $wallet, $direction, $units);

            return $existing;
        }
    }

    private function assertSameOperation(WalletLedgerEntry $entry, WalletAccount $wallet, string $direction, int $units): void
    {
        if ((int) $entry->wallet_account_id !== (int) $wallet->getKey() || $entry->direction !== $direction || (int) $entry->units !== $units) {
            throw ValidationException::withMessages(['idempotency_key' => __('errors.wallet.idempotency_key_reused')]);
        }
    }
}
