<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ReferralReward extends Model
{
    public const CREDITED = 'credited';

    public const PENDING_REVIEW = 'pending_review';

    public const VOIDED = 'voided';

    public const REVERSED = 'reversed';

    /** Every reward waits for an admin: always the first reason of a new reward. */
    public const HOLD_ADMIN_APPROVAL = 'admin_approval_required';

    public const HOLD_PROGRAM_PAUSED = 'program_paused';

    public const HOLD_MONTHLY_CAP = 'monthly_cap';

    public const HOLD_LIFETIME_CAP = 'lifetime_cap';

    public const HOLD_STRONG_RISK = 'strong_risk';

    public const HOLD_REFERRER_INACTIVE = 'referrer_inactive';

    public const HOLD_ACCOUNT_TYPE_CHANGED = 'account_type_changed';

    public const HOLD_PLAY_QUALIFIED_LIMIT = 'play_qualified_limit';

    public const REVERSAL_REFUND = 'refund';

    public const REVERSAL_DISPUTE_LOST = 'dispute_lost';

    public const REVERSAL_REFUND_AND_DISPUTE = 'refund_and_dispute';

    public const CASE_NONE = 'none';

    public const CASE_OPEN = 'open';

    public const CASE_RESOLVED = 'resolved';

    public const CASE_REASON_REVERSAL = 'reversal';

    public const CASE_REASON_DISPUTE_PENDING = 'dispute_pending';

    /** Ids, amounts and state are set by services with forceFill. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'coins' => 'integer',
            'threshold_minor' => 'integer',
            'qualifying_minor' => 'integer',
            'hold_reasons' => 'array',
            'play_qualified' => 'boolean',
            'credited_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'reversed_units' => 'integer',
            'reversal_shortfall' => 'integer',
            'reversed_at' => 'immutable_datetime',
            'case_resolved_at' => 'immutable_datetime',
        ];
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(Referral::class);
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_user_id');
    }

    public function creditLedgerEntry(): BelongsTo
    {
        return $this->belongsTo(WalletLedgerEntry::class, 'credit_ledger_entry_id');
    }

    public function reversalLedgerEntry(): BelongsTo
    {
        return $this->belongsTo(WalletLedgerEntry::class, 'reversal_ledger_entry_id');
    }

    public function approvedByAdmin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'approved_by_admin_id');
    }

    public function voidedByAdmin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'voided_by_admin_id');
    }

    public function caseResolvedByAdmin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'case_resolved_by_admin_id');
    }
}
