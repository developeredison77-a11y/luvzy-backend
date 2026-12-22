<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\CoinRevenueSettingRevision;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\HostEarningsService;
use Illuminate\Support\Carbon;

/**
 * Earnings maturation. Interaction earnings (calls, chat packs, gifts) credited less than N days ago are "pending":
 * they sit in the earnings wallet but are not withdrawable yet, so a later chargeback or refund can recover from
 * them. Debits other than withdrawal reservations (clawbacks, recoveries) are taken from pending first.
 *
 * Since 2026-12-21 this no longer gates withdrawals: HostWithdrawalService treats fresh earnings as withdrawable at
 * once. The admin setting `finance.earnings_hold_days` (default config earnings.hold_days = 7) is now the
 * informational suggested payout window (requested_at + N days) shown to admins and hosts; it never blocks or
 * expires a request. Nothing in production calls pending() any more (only maturity() did); clawbacks and
 * recoveries never used it. Legacy description follows.
 *
 * N is the admin setting `finance.earnings_hold_days`. Earnings credited
 * before the hold was introduced (before the `finance.earnings_hold_started_at` marker) count as matured.
 */
final class EarningsMaturationService
{
    public const SETTING_DAYS = 'finance.earnings_hold_days';

    public const SETTING_STARTED_AT = 'finance.earnings_hold_started_at';

    public const MAX_DAYS = 90;

    public function __construct(private readonly CoinRevenueSettingsService $settings) {}

    public function holdDays(): int
    {
        $value = $this->settings->currentValue(self::SETTING_DAYS, config('earnings.hold_days', 7));

        return is_numeric($value) ? max(0, min(self::MAX_DAYS, (int) $value)) : 7;
    }

    /** Earnings credited before this instant predate the hold and count as matured. Null: no legacy earnings exist. */
    public function startedAt(): ?Carbon
    {

        $revision = CoinRevenueSettingRevision::query()->where('setting_key', self::SETTING_STARTED_AT)->orderBy('id')->first();

        return $revision?->effective_from ? Carbon::instance($revision->effective_from) : null;
    }

    /**
     * Pending (not yet withdrawable) paise of one earnings wallet: young earning credits minus young non-withdrawal debits.
     *
     * @return array{pending: int, next_release_at: ?Carbon}
     */
    public function pending(WalletAccount $wallet): array
    {
        $days = $this->holdDays();
        if ($days === 0) {
            return ['pending' => 0, 'next_release_at' => null];
        }
        $since = now()->subDays($days);
        $startedAt = $this->startedAt();
        if ($startedAt !== null && $startedAt->greaterThan($since)) {
            $since = $startedAt;
        }

        $base = WalletLedgerEntry::query()->where('wallet_account_id', $wallet->getKey())->where('created_at', '>', $since);
        $credits = (clone $base)->where('direction', 'credit')
            ->whereIn('reference_type', [HostEarningsService::CALL_EARNING, HostEarningsService::CHAT_EARNING, HostEarningsService::GIFT_EARNING]);
        $young = (int) (clone $credits)->sum('units');
        $recovered = (int) (clone $base)->where('direction', 'debit')->where('reference_type', '!=', 'withdrawal_reservation')->sum('units');
        $pending = max(0, $young - $recovered);
        $oldest = $pending > 0 ? (clone $credits)->min('created_at') : null;

        return [
            'pending' => $pending,
            'next_release_at' => $oldest !== null ? Carbon::parse($oldest, 'UTC')->addDays($days) : null,
        ];
    }
}
