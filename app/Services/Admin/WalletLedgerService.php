<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Calls\CallService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WalletLedgerService
{
    public function adjust(Request $request, AdminUser $actor, WalletAccount $account, string $direction, int $units, string $key, string $reason): WalletLedgerEntry
    {
        try {
            return DB::transaction(function () use ($request, $actor, $account, $direction, $units, $key, $reason): WalletLedgerEntry {
                $locked = WalletAccount::query()->lockForUpdate()->findOrFail($account->getKey());
                $existing = WalletLedgerEntry::query()->where('idempotency_key', $key)->first();

                if ($existing) {
                    $this->assertSameOperation($existing, $locked, $direction, $units);

                    return $existing;
                }

                if (! $locked->is_active) {
                    throw ValidationException::withMessages(['wallet' => 'This wallet account is inactive.']);
                }

                $balance = $locked->balance_units;
                if ($direction === 'debit' && $units > $balance) {
                    throw ValidationException::withMessages(['units' => 'The adjustment would make the wallet balance negative.']);
                }
                if ($direction === 'credit' && $balance > PHP_INT_MAX - $units) {
                    throw ValidationException::withMessages(['units' => 'The resulting balance exceeds the supported integer range.']);
                }

                $nextBalance = $direction === 'credit' ? $balance + $units : $balance - $units;
                $locked->forceFill(['balance_units' => $nextBalance])->save();
                $entry = WalletLedgerEntry::query()->create([
                    'wallet_account_id' => $locked->getKey(),
                    'direction' => $direction,
                    'units' => $units,
                    'balance_after' => $nextBalance,
                    'idempotency_key' => $key,
                    'reference_type' => 'admin_adjustment',
                    'reference_id' => $key,
                    'admin_user_id' => $actor->getKey(),
                    'reason' => $reason,
                ]);
                if ($direction === 'credit' && $locked->asset_type === 'coins') {
                    // Credited coins can fund an ongoing paid call; prepay its next minute and tell the apps after commit.
                    $creditedUserId = (int) $locked->user_id;
                    DB::afterCommit(static fn () => app(CallService::class)->refreshCallsAfterCoinsAvailable($creditedUserId));
                }

                app(AdminAuditService::class)->record(
                    $request,
                    'wallets.adjustment',
                    'succeeded',
                    $actor,
                    WalletAccount::class,
                    $locked->getKey(),
                    $reason,
                    ['balance_units' => $balance],
                    ['balance_units' => $nextBalance, 'direction' => $direction, 'units' => $units, 'ledger_entry_id' => $entry->id],
                );

                return $entry;
            });
        } catch (QueryException $exception) {
            $existing = WalletLedgerEntry::query()->where('idempotency_key', $key)->first();
            if (! $existing) {
                throw $exception;
            }

            $this->assertSameOperation($existing, $account, $direction, $units);

            return $existing;
        }
    }

    private function assertSameOperation(WalletLedgerEntry $entry, WalletAccount $account, string $direction, int $units): void
    {
        if ($entry->wallet_account_id !== $account->getKey() || $entry->direction !== $direction || $entry->units !== $units) {
            throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different wallet operation.']);
        }
    }
}
