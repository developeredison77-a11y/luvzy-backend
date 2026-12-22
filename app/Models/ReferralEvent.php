<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only audit trail of a referral. Never updated or deleted. */
final class ReferralEvent extends Model
{
    public const UPDATED_AT = null;

    public const ATTRIBUTED = 'attributed';

    public const EVALUATED = 'evaluated';

    public const QUALIFIED = 'qualified';

    public const REWARD_CREDITED = 'reward_credited';

    public const REWARD_HELD = 'reward_held';

    public const REWARD_APPROVED = 'reward_approved';

    public const REWARD_VOIDED = 'reward_voided';

    public const REWARD_REVERSED = 'reward_reversed';

    public const CASE_OPENED = 'case_opened';

    public const CASE_RESOLVED = 'case_resolved';

    public const RISK_FLAGGED = 'risk_flagged';

    public const REVIEWED = 'reviewed';

    public const EARNINGS_HELD = 'earnings_held';

    public const EARNINGS_RELEASED = 'earnings_released';

    public const NOTE = 'note';

    public const CODE_DISABLED = 'code_disabled';

    public const CODE_ENABLED = 'code_enabled';

    /** Ids and actor are set by services with forceFill. */
    protected $fillable = ['type', 'data', 'note'];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'immutable_datetime'];
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(Referral::class);
    }

    public function reward(): BelongsTo
    {
        return $this->belongsTo(ReferralReward::class, 'referral_reward_id');
    }

    public function actorAdmin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'actor_admin_id');
    }
}
