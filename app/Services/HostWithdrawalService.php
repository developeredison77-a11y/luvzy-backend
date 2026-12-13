<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalPayoutDetails;
use App\Models\WithdrawalRequest;
use App\Models\WithdrawalStatusHistory;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Wallet\CallEarningsReceivableService;
use App\Services\Wallet\EarningsMaturationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class HostWithdrawalService
{
    public const RESERVED_STATUSES = ['pending', 'under_review', 'approved', 'processing'];

    /** With $lock (inside a transaction), the wallet and receivable are read as locked, latest-committed rows. */
    public function eligibility(User $host, bool $lock = false): array
    {
        $wallet = $lock
            ? WalletAccount::query()->where('user_id', $host->getKey())
                ->where('asset_type', 'earnings')->where('unit_code', 'INR_PAISE')
                ->where('is_active', true)->lockForUpdate()->first()
            : app(HostEarningsService::class)->earningsWallet($host);
        $minimum = $this->minimumAmountPaise();
        $payoutQuery = HostPayoutAccount::query()->where('user_id', $host->getKey());
        $payout = $lock ? $payoutQuery->lockForUpdate()->first() : $payoutQuery->first();
        $maturity = $wallet ? $this->maturity($host, $wallet, $lock) : null;
        $balance = $maturity['available'] ?? null;
        $checks = [
            ['key' => 'host_account', 'label' => __('withdrawals.eligibility.host_account'), 'passed' => $host->is_verified === true],
            ['key' => 'minimum_balance', 'label' => __('withdrawals.eligibility.minimum_balance'), 'passed' => $minimum !== null && $balance !== null && $balance >= $minimum],
            ['key' => 'payout_account', 'label' => __('withdrawals.eligibility.payout_account'), 'passed' => $payout !== null],
            ['key' => 'account_verification', 'label' => __('withdrawals.eligibility.account_verification'), 'passed' => $payout?->verification_status === 'verified'],
            ['key' => 'earnings_wallet', 'label' => __('withdrawals.eligibility.earnings_wallet'), 'passed' => $wallet !== null],
            // Paused while the LUVZY team reviews a refunded or charged-back payment that paid her (EarningsHoldService).
            ['key' => 'earnings_review', 'label' => __('withdrawals.eligibility.earnings_review'), 'passed' => $host->earnings_held_at === null],
        ];
        $blocking = array_values(array_map(
            static fn (array $check): string => $check['label'],
            array_filter($checks, static fn (array $check): bool => ! $check['passed']),
        ));

        return [
            'is_eligible' => $blocking === [],
            'minimum_withdrawal' => app(HostEarningsService::class)->balanceRupees($minimum),
            'withdrawable_balance' => app(HostEarningsService::class)->balanceRupees($balance),
            'maximum_withdrawal' => app(HostEarningsService::class)->balanceRupees($balance),
            // Earnings newer than the hold period are pending: counted in the wallet, not withdrawable yet.
            'pending_balance' => app(HostEarningsService::class)->balanceRupees($maturity['pending'] ?? null),
            'pending_next_release_at' => ($maturity['next_release_at'] ?? null)?->toIso8601String(),
            'earnings_hold_days' => app(EarningsMaturationService::class)->holdDays(),
            'currency' => 'INR',
            'checks' => $checks,
            'blocking_reasons' => $blocking,
        ];
    }

    public function create(User $host, string $amount, int $payoutAccountId, string $idempotencyKey): WithdrawalRequest
    {
        $amountPaise = $this->toPaise($amount);

        try {
            return DB::transaction(function () use ($host, $amountPaise, $payoutAccountId, $idempotencyKey): WithdrawalRequest {
                $lockedHost = User::query()->lockForUpdate()->findOrFail($host->getKey());
                // Plain read on purpose. The host lock is this transaction's first statement and locking reads do not
                // create the REPEATABLE READ read view, so this first consistent read sees same-host duplicates committed
                // while we waited. A locking read would take a gap lock on the unique idempotency_key index and deadlock
                // concurrent inserts from other hosts; cross-host duplicates are caught by the unique index and the catch below.
                $existing = WithdrawalRequest::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    $this->assertSameRequest($existing, $host, $amountPaise, $payoutAccountId);

                    return $existing;
                }

                $host = app(HostEarningsService::class)->eligibleHost($lockedHost);
                // Lock order stays host -> payout account -> earnings wallet; a missing account still fails after the eligibility checks.
                $payout = HostPayoutAccount::query()->where('user_id', $host->getKey())->lockForUpdate()->find($payoutAccountId);
                $eligibility = $this->eligibility($host, true);
                if (! $eligibility['is_eligible']) {
                    throw ValidationException::withMessages(['withdrawal' => $eligibility['blocking_reasons']]);
                }
                $minimum = $this->minimumAmountPaise();
                if ($minimum === null || $amountPaise < $minimum) {
                    throw ValidationException::withMessages(['amount' => __('errors.withdrawals.below_minimum')]);
                }

                if (! $payout) {
                    throw (new ModelNotFoundException)->setModel(HostPayoutAccount::class, [$payoutAccountId]);
                }
                if ($payout->verification_status !== 'verified') {
                    throw ValidationException::withMessages(['payout_account_id' => __('errors.withdrawals.payout_not_verified')]);
                }

                $wallet = WalletAccount::query()->where('user_id', $host->getKey())
                    ->where('asset_type', 'earnings')->where('unit_code', 'INR_PAISE')
                    ->where('is_active', true)->lockForUpdate()->first();
                $spendable = $wallet ? $this->maturity($host, $wallet, true)['available'] : 0;
                if (! $wallet || $amountPaise > $spendable) {
                    throw ValidationException::withMessages(['amount' => __('errors.withdrawals.exceeds_balance')]);
                }

                $reference = (string) Str::uuid();
                $withdrawal = new WithdrawalRequest;
                $withdrawal->forceFill([
                    'request_reference' => $reference,
                    'user_id' => $host->getKey(),
                    'amount_minor' => $amountPaise,
                    'currency' => 'INR',
                    'status' => 'pending',
                    'requested_at' => now(),
                    'idempotency_key' => $idempotencyKey,
                    'payout_account_id' => $payout->getKey(),
                ]);
                $withdrawal->save();
                $withdrawal = WithdrawalRequest::query()->findOrFail($withdrawal->getKey());

                $nextBalance = $wallet->balance_units - $amountPaise;
                $wallet->forceFill(['balance_units' => $nextBalance])->save();
                WalletLedgerEntry::query()->create([
                    'wallet_account_id' => $wallet->getKey(),
                    'direction' => 'debit',
                    'units' => $amountPaise,
                    'balance_after' => $nextBalance,
                    'idempotency_key' => 'withdrawal:'.$reference.':reserve',
                    'reference_type' => 'withdrawal_reservation',
                    'reference_id' => $reference,
                    'reason' => 'Funds reserved for host withdrawal request.',
                ]);

                WithdrawalPayoutDetails::query()->create([
                    'withdrawal_request_id' => $withdrawal->getKey(),
                    'account_holder_name' => $payout->account_holder_name,
                    'bank_name' => $payout->bank_name,
                    'account_number' => $payout->account_number,
                    'ifsc_code' => $payout->ifsc_code,
                    'is_demo' => false,
                ]);
                WithdrawalStatusHistory::query()->create([
                    'withdrawal_request_id' => $withdrawal->getKey(),
                    'from_status' => null,
                    'to_status' => 'pending',
                    'reason' => 'Host withdrawal requested; amount reserved for administrative review.',
                ]);

                return $withdrawal->load('payoutDetails');
            });
        } catch (QueryException $exception) {
            $existing = WithdrawalRequest::query()->where('idempotency_key', $idempotencyKey)->first();
            if (! $existing) {
                throw $exception;
            }
            $this->assertSameRequest($existing, $host, $amountPaise, $payoutAccountId);

            return $existing;
        }
    }

    public function releaseReservation(WithdrawalRequest $withdrawal): void
    {
        if (! in_array($withdrawal->status, ['rejected', 'cancelled', 'failed'], true)) {
            return;
        }

        DB::transaction(function () use ($withdrawal): void {
            $reserveKey = 'withdrawal:'.$withdrawal->request_reference.':reserve';
            $reservation = WalletLedgerEntry::query()->where('idempotency_key', $reserveKey)->first();
            if (! $reservation) {
                return;
            }

            $releaseKey = 'withdrawal:'.$withdrawal->request_reference.':release';
            if (WalletLedgerEntry::query()->where('idempotency_key', $releaseKey)->exists()) {
                return;
            }
            $wallet = WalletAccount::query()->lockForUpdate()->findOrFail($reservation->wallet_account_id);
            if ($wallet->balance_units > PHP_INT_MAX - $reservation->units) {
                throw ValidationException::withMessages(['withdrawal' => 'The wallet balance cannot safely release this reservation.']);
            }
            $next = $wallet->balance_units + $reservation->units;
            $wallet->forceFill(['balance_units' => $next])->save();
            WalletLedgerEntry::query()->create([
                'wallet_account_id' => $wallet->getKey(),
                'direction' => 'credit',
                'units' => $reservation->units,
                'balance_after' => $next,
                'idempotency_key' => $releaseKey,
                'reference_type' => 'withdrawal_release',
                'reference_id' => $withdrawal->request_reference,
                'reason' => 'Withdrawal reservation released after request rejection.',
            ]);
            app(CallEarningsReceivableService::class)->collect($wallet);
        });
    }

    /**
     * Wallet balance split into what can be withdrawn now and what is still maturing (EarningsMaturationService).
     * Pending is capped at what is left after receivables and legacy requests, so available never goes below zero.
     *
     * @return array{available: int, pending: int, next_release_at: ?Carbon}
     */
    private function maturity(User $host, WalletAccount $wallet, bool $lock): array
    {
        $free = max(0, $wallet->balance_units - $this->unreservedOutstandingPaise($host) - app(CallEarningsReceivableService::class)->outstanding((int) $host->getKey(), $lock));
        $pending = app(EarningsMaturationService::class)->pending($wallet);
        $held = min($free, $pending['pending']);

        return ['available' => $free - $held, 'pending' => $held, 'next_release_at' => $held > 0 ? $pending['next_release_at'] : null];
    }

    private function minimumAmountPaise(): ?int
    {
        if (! Schema::hasTable('coin_revenue_setting_revisions')) {
            return null;
        }
        $value = app(CoinRevenueSettingsService::class)->currentValue('finance.minimum_settlement_minor');

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** Older withdrawal rows predate wallet reservations; keep them encumbered until reconciled. */
    private function unreservedOutstandingPaise(User $host): int
    {
        return (int) WithdrawalRequest::query()->where('user_id', $host->getKey())
            ->whereIn('status', self::RESERVED_STATUSES)
            ->whereNotExists(static function ($query): void {
                $query->selectRaw('1')->from('wallet_ledger_entries')
                    ->whereColumn('wallet_ledger_entries.reference_id', 'withdrawal_requests.request_reference')
                    ->where('wallet_ledger_entries.reference_type', 'withdrawal_reservation');
            })->sum('amount_minor');
    }

    private function toPaise(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';
        if (strlen($whole) > 12) {
            throw ValidationException::withMessages(['amount' => __('errors.withdrawals.amount_too_large')]);
        }

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function assertSameRequest(WithdrawalRequest $existing, User $host, int $amount, int $payoutAccountId): void
    {
        if ((int) $existing->user_id !== (int) $host->getKey()
            || (int) $existing->amount_minor !== $amount
            || (int) $existing->payout_account_id !== $payoutAccountId) {
            throw ValidationException::withMessages(['idempotency_key' => __('errors.withdrawals.idempotency_key_reused')]);
        }
    }
}
