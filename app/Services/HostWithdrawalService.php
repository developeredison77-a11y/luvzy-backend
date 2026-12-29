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
use App\Services\Fraud\PayoutAccountFingerprintService;
use App\Services\Referrals\ReferralEarningsHoldService;
use App\Services\Wallet\CallEarningsReceivableService;
use App\Services\Wallet\EarningsMaturationService;
use App\Services\Wallet\WithdrawalFee;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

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

        $rates = app(WithdrawalFee::class)->ratesFor($host);

        return [
            'withdrawal_fee' => [
                'service_fee_basis_points' => $rates['bps'],
                'service_fee_percent' => sprintf('%d.%02d', intdiv($rates['bps'], 100), $rates['bps'] % 100),
                'handling_charge' => app(HostEarningsService::class)->balanceRupees($rates['handling']),
                'rounding' => 'half_up_paise',
            ],
            'is_eligible' => $blocking === [],
            'minimum_withdrawal' => app(HostEarningsService::class)->balanceRupees($minimum),
            'withdrawable_balance' => app(HostEarningsService::class)->balanceRupees($balance),
            'maximum_withdrawal' => app(HostEarningsService::class)->balanceRupees($balance),
            // Kept for older clients; earnings no longer wait before they are withdrawable, so pending is always 0.
            'pending_balance' => app(HostEarningsService::class)->balanceRupees($maturity['pending'] ?? null),
            // Part of her balance under review because referral reward coins paid it (ReferralEarningsHoldService); never withdrawable meanwhile.
            'referral_review_balance' => app(HostEarningsService::class)->balanceRupees($maturity['referral_held'] ?? 0),
            'pending_next_release_at' => ($maturity['next_release_at'] ?? null)?->toIso8601String(),
            'earnings_hold_days' => app(EarningsMaturationService::class)->holdDays(),
            // Informational suggested payout window after a request; never blocks or expires a request.
            'payout_target_days' => app(EarningsMaturationService::class)->holdDays(),
            'currency' => 'INR',
            'checks' => $checks,
            'blocking_reasons' => $blocking,
        ];
    }

    /** The expected fee values are what the client showed her; a mismatch with the current rates refuses the request. */
    public function create(User $host, string $amount, int $payoutAccountId, string $idempotencyKey, ?int $expectedFeeBps = null, ?string $expectedHandlingCharge = null): WithdrawalRequest
    {
        $amountPaise = $this->toPaise($amount);
        $expectedHandlingPaise = $expectedHandlingCharge === null ? null : $this->toPaise($expectedHandlingCharge);

        // Outside the transaction, engine lock order: bring pending-dispute holds of this host up to date first.
        app(ReferralEarningsHoldService::class)->refreshPendingForHost((int) $host->getKey());

        try {
            return DB::transaction(function () use ($host, $amountPaise, $payoutAccountId, $idempotencyKey, $expectedFeeBps, $expectedHandlingPaise): WithdrawalRequest {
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

                // Snapshot of the fee at creation; it is never recalculated. The full (gross) amount is what gets reserved.
                $rates = app(WithdrawalFee::class)->ratesFor($host);
                if (($expectedFeeBps !== null && $expectedFeeBps !== $rates['bps']) || ($expectedHandlingPaise !== null && $expectedHandlingPaise !== $rates['handling'])) {
                    throw ValidationException::withMessages(['amount' => __('errors.withdrawals.fee_changed')]);
                }
                try {
                    $quote = WithdrawalFee::quote($amountPaise, $rates['bps'], $rates['handling']);
                } catch (InvalidArgumentException) {
                    $quote = null;
                }
                if ($quote === null || $quote['net'] < 1) {
                    throw ValidationException::withMessages(['amount' => __('errors.withdrawals.below_minimum')]);
                }

                $reference = (string) Str::uuid();
                $withdrawal = new WithdrawalRequest;
                $now = now();
                $withdrawal->forceFill([
                    'request_reference' => $reference,
                    'user_id' => $host->getKey(),
                    'amount_minor' => $amountPaise,
                    'service_fee_bps' => $quote['bps'],
                    'service_fee_minor' => $quote['fee'],
                    'handling_charge_minor' => $quote['handling'],
                    'net_payable_minor' => $quote['net'],
                    'currency' => 'INR',
                    'status' => 'pending',
                    'requested_at' => $now,
                    'suggested_payout_at' => $now->copy()->addDays(app(EarningsMaturationService::class)->holdDays()),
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

                $snapshot = [
                    'withdrawal_request_id' => $withdrawal->getKey(),
                    'account_holder_name' => $payout->account_holder_name,
                    'bank_name' => $payout->bank_name,
                    'account_number' => $payout->account_number,
                    'ifsc_code' => $payout->ifsc_code,
                    'is_demo' => false,
                ];
                // Keyed hashes of the account and the bank, so shared accounts can be found without decrypting every snapshot.
                if (Schema::hasColumn('withdrawal_payout_details', 'account_fingerprint')) {
                    $snapshot['account_fingerprint'] = PayoutAccountFingerprintService::fingerprint((string) $payout->account_number, (string) $payout->ifsc_code);
                    $bankFingerprint = PayoutAccountFingerprintService::bankFingerprint((string) $payout->account_number, (string) $payout->ifsc_code);
                    // bankFingerprint() returns '' when it cannot fingerprint; store none rather than an empty string.
                    $snapshot['bank_fingerprint'] = $bankFingerprint !== '' ? $bankFingerprint : null;
                }
                // forceFill: the fingerprints are not mass assignable on the immutable snapshot model.
                (new WithdrawalPayoutDetails)->forceFill($snapshot)->save();
                WithdrawalStatusHistory::query()->create([
                    'withdrawal_request_id' => $withdrawal->getKey(),
                    'from_status' => null,
                    'to_status' => 'pending',
                    'reason' => 'Host withdrawal requested; amount reserved for administrative review.',
                    // The fee snapshot as it was at creation, in the append-only trail.
                    'metadata' => [
                        'gross_minor' => $quote['gross'],
                        'service_fee_bps' => $quote['bps'],
                        'service_fee_minor' => $quote['fee'],
                        'handling_charge_minor' => $quote['handling'],
                        'net_payable_minor' => $quote['net'],
                    ],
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

    /**
     * The host cancels her own pending request and gets the reserved amount back. Lock order: withdrawal row, then
     * earnings wallet and receivables (inside releaseReservation); the user row is never locked here.
     */
    public function cancel(User $host, int $withdrawalId): WithdrawalRequest
    {
        return DB::transaction(function () use ($host, $withdrawalId): WithdrawalRequest {
            $locked = WithdrawalRequest::query()->lockForUpdate()->find($withdrawalId);
            if ($locked === null || (int) $locked->user_id !== (int) $host->getKey()) {
                abort(404);
            }
            if ($locked->status === 'cancelled') {
                return $locked->load('payoutDetails');
            }
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['withdrawal' => __('errors.withdrawals.cannot_cancel')]);
            }

            $locked->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
            WithdrawalStatusHistory::query()->create([
                'withdrawal_request_id' => $locked->getKey(),
                'admin_user_id' => null,
                'from_status' => 'pending',
                'to_status' => 'cancelled',
                'reason' => 'Host cancelled the withdrawal request; the reserved amount was released.',
            ]);
            $this->releaseReservation($locked);

            return $locked->load('payoutDetails');
        });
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
                'reason' => match ($withdrawal->status) {
                    'failed' => 'Withdrawal reservation released after a failed payout.',
                    'cancelled' => 'Withdrawal reservation released after the host cancelled the request.',
                    default => 'Withdrawal reservation released after request rejection.',
                },
            ]);
            app(CallEarningsReceivableService::class)->collect($wallet);
        });
    }

    /**
     * Withdrawable split. Fresh earnings are withdrawable immediately: available is the wallet balance minus legacy
     * unreserved requests and call-earnings receivables, and nothing is pending. The admin day setting
     * (EarningsMaturationService::holdDays) is only an informational suggested payout window.
     *
     * Active referral holds (ReferralEarningsHoldService) are subtracted too: only the attributed paise stay put, the rest remains withdrawable.
     *
     * @return array{available: int, pending: int, next_release_at: ?Carbon, referral_held: int}
     */
    private function maturity(User $host, WalletAccount $wallet, bool $lock): array
    {
        $others = $this->unreservedOutstandingPaise($host) + app(CallEarningsReceivableService::class)->outstanding((int) $host->getKey(), $lock);
        $held = app(ReferralEarningsHoldService::class)->activeHeldPaise((int) $host->getKey(), $lock);
        $free = max(0, $wallet->balance_units - $others - $held);

        return ['available' => $free, 'pending' => 0, 'next_release_at' => null, 'referral_held' => min($held, max(0, $wallet->balance_units - $others))];
    }

    /**
     * What approving or paying this request would release of the host's referral-held earnings. The request's amount is
     * already out of the wallet (reserved), so only the remaining balance protects the held paise. A request without a
     * reservation entry (older rows) is still inside the balance, so it counts as outstanding like any other. Caller holds the host
     * and earnings wallet locks inside a transaction (lock = true); false is a plain read for display.
     *
     * @return array{held: int, blocking: int, referral_ids: list<int>}
     */
    public function referralHoldPosition(User $host, WithdrawalRequest $request, bool $lock = true): array
    {
        // Earnings wallet first, then receivables, then hold rows (the lock order of every path).
        $walletQuery = WalletAccount::query()->where('user_id', $host->getKey())->where('asset_type', 'earnings')->where('unit_code', 'INR_PAISE');
        $balance = (int) ($lock ? $walletQuery->lockForUpdate() : $walletQuery)->value('balance_units');
        $remaining = max(0, $balance - $this->unreservedOutstandingPaise($host) - app(CallEarningsReceivableService::class)->outstanding((int) $host->getKey(), $lock));
        $held = app(ReferralEarningsHoldService::class)->activeHeldPaise((int) $host->getKey(), $lock);
        if ($held <= 0) {
            return ['held' => 0, 'blocking' => 0, 'referral_ids' => []];
        }
        $referralIds = DB::table('referral_earning_holds')->join('referral_rewards', 'referral_rewards.id', '=', 'referral_earning_holds.referral_reward_id')
            ->where('referral_earning_holds.host_user_id', $host->getKey())->where('referral_earning_holds.status', 'active')
            ->distinct()->orderBy('referral_rewards.referral_id')->pluck('referral_rewards.referral_id')->map(static fn ($id): int => (int) $id)->all();

        return ['held' => $held, 'blocking' => max(0, $held - $remaining), 'referral_ids' => $referralIds];
    }

    private function minimumAmountPaise(): ?int
    {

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
