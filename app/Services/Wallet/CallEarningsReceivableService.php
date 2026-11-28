<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\WalletAccount;
use App\Models\WithdrawalRequest;
use App\Services\HostWithdrawalService;
use Illuminate\Support\Facades\DB;

/** Collect outstanding call earning reversals from later available earnings, never creating a negative wallet. */
final class CallEarningsReceivableService
{
    public function __construct(private readonly MemberWalletService $wallets) {}

    /** With $lock, read the latest committed rows (needed under REPEATABLE READ); take it after the earnings wallet lock. */
    public function outstanding(int $hostId, bool $lock = false): int
    {
        $query = DB::table('call_minute_reversals')->where('host_user_id', $hostId)
            ->selectRaw('COALESCE(SUM(receivable_paise - recovered_paise), 0) as total');

        return (int) ($lock ? $query->lockForUpdate() : $query)->value('total');
    }

    /** Legacy pending withdrawals may not yet have a reservation ledger debit. */
    public function recoverable(WalletAccount $wallet): int
    {
        $reserved = (int) WithdrawalRequest::query()->where('user_id', $wallet->user_id)
            ->whereIn('status', HostWithdrawalService::RESERVED_STATUSES)
            ->whereNotExists(static function ($query): void {
                $query->selectRaw('1')->from('wallet_ledger_entries')
                    ->whereColumn('wallet_ledger_entries.reference_id', 'withdrawal_requests.request_reference')
                    ->where('wallet_ledger_entries.reference_type', 'withdrawal_reservation');
            })->sum('amount_minor');

        return max(0, (int) $wallet->balance_units - $reserved);
    }

    /** Caller must have an outer transaction; serialize on the earnings wallet before receivable rows. */
    public function collect(WalletAccount $wallet): void
    {
        $wallet = WalletAccount::query()->lockForUpdate()->findOrFail($wallet->getKey());
        if ($wallet->user_id === null || ! $wallet->is_active) {
            return;
        }
        $rows = DB::table('call_minute_reversals')->where('host_user_id', $wallet->user_id)
            ->whereColumn('recovered_paise', '<', 'receivable_paise')->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $row) {
            $amount = min($this->recoverable($wallet), (int) $row->receivable_paise - (int) $row->recovered_paise);
            if ($amount <= 0) {
                break;
            }
            $recovered = (int) $row->recovered_paise + $amount;
            $this->wallets->debit($wallet, $amount, "call-reversal:{$row->id}:recover:{$recovered}", 'call_earning_receivable_recovery', (string) $row->call_session_id, 'Recovery of a previous call earning reversal.');
            DB::table('call_minute_reversals')->where('id', $row->id)->update(['recovered_paise' => $recovered]);
        }
    }
}
