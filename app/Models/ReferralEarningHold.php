<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Part of one host earning (paise) under review because referral reward coins paid it. Never moves money: only status
 * and the release fields change after insert. Created and released by ReferralEarningsHoldService only.
 */
final class ReferralEarningHold extends Model
{
    public const BASIS_DISPUTE_PENDING = 'dispute_pending';

    public const BASIS_REVERSAL = 'reversal';

    public const ACTIVE = 'active';

    public const RELEASED = 'released';

    public const REASON_DISPUTE_CLEARED = 'dispute_cleared';

    public const REASON_SUPERSEDED = 'superseded_by_reversal';

    public const REASON_RECOVERED = 'recovered_from_referrer';

    public const REASON_SOURCE_REVERSED = 'source_reversed';

    public const REASON_CASE_RESOLVED = 'case_resolved';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'attributed_coins' => 'integer',
            'held_paise' => 'integer',
            'released_at' => 'immutable_datetime',
        ];
    }

    public function reward(): BelongsTo
    {
        return $this->belongsTo(ReferralReward::class, 'referral_reward_id');
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_user_id');
    }

    public function debitEntry(): BelongsTo
    {
        return $this->belongsTo(WalletLedgerEntry::class, 'debit_ledger_entry_id');
    }

    public function earningEntry(): BelongsTo
    {
        return $this->belongsTo(WalletLedgerEntry::class, 'earning_ledger_entry_id');
    }
}
