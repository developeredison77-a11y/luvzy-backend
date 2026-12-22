<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class Referral extends Model
{
    public const PENDING = 'pending';

    public const QUALIFIED = 'qualified';

    public const SOURCE_APP = 'app';

    public const SOURCE_WEBSITE = 'website';

    public const RISK_NONE = 'none';

    public const RISK_WEAK = 'weak';

    public const RISK_STRONG = 'strong';

    /** Code, user ids, snapshots and state are set by services with forceFill. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'qualifying_minor' => 'integer',
            'retained_minor' => 'integer',
            'qualified_at' => 'immutable_datetime',
            'risk_flags' => 'array',
            'suspicious' => 'boolean',
            'reviewed_at' => 'immutable_datetime',
            'last_evaluated_at' => 'immutable_datetime',
        ];
    }

    public function code(): BelongsTo
    {
        return $this->belongsTo(ReferralCode::class, 'referral_code_id');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_user_id');
    }

    public function referred(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_user_id');
    }

    public function reviewedByAdmin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'reviewed_by_admin_id');
    }

    public function reward(): HasOne
    {
        return $this->hasOne(ReferralReward::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ReferralEvent::class);
    }
}
