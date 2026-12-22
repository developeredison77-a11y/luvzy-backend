<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\CallSessionPushObserver;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Date;

#[ObservedBy(CallSessionPushObserver::class)]
final class CallSession extends Model
{
    public const STATUS_RINGING = 'ringing';

    public const STATUS_ONGOING = 'ongoing';

    public const STATUS_ENDED = 'ended';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_MISSED = 'missed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    /** Statuses that keep a participant busy. */
    public const ACTIVE_STATUSES = [self::STATUS_RINGING, self::STATUS_ONGOING];

    /** Written only by call services from validated, server-derived values, never straight from request input. */
    protected $fillable = [
        'caller_id', 'callee_id', 'type', 'mode', 'status', 'channel_name', 'idempotency_key',
        'rate_coins_per_minute', 'is_billable', 'commission_percentage', 'coin_value_micro_inr', 'host_call_plan_id',
        'billed_minutes', 'coins_charged', 'host_earnings_paise', 'gift_coins', 'gift_count', 'gift_host_earnings_paise',
        'ring_expires_at', 'answered_at', 'ended_at', 'funded_until', 'end_reason', 'ended_by_user_id',
        'caller_last_seen_at', 'callee_last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'rate_coins_per_minute' => 'integer',
            'is_billable' => 'boolean',
            'commission_percentage' => 'decimal:2',
            'coin_value_micro_inr' => 'integer',
            'billed_minutes' => 'integer',
            'coins_charged' => 'integer',
            'host_earnings_paise' => 'integer',
            'gift_coins' => 'integer',
            'gift_count' => 'integer',
            'gift_host_earnings_paise' => 'integer',
            'ring_expires_at' => 'immutable_datetime',
            'caller_hidden_at' => 'immutable_datetime',
            'callee_hidden_at' => 'immutable_datetime',
        ];
    }

    /**
     * Billing compares elapsed time with exact 60 s boundaries, so these five columns are `timestamp(6)` and keep
     * microseconds. A custom cast format only affects serialization, not what Eloquent writes (it would still store
     * whole seconds), so they use explicit accessors instead of a datetime cast. Other date columns are unchanged.
     */
    protected function answeredAt(): Attribute
    {
        return $this->microsecondTimestamp();
    }

    protected function endedAt(): Attribute
    {
        return $this->microsecondTimestamp();
    }

    protected function fundedUntil(): Attribute
    {
        return $this->microsecondTimestamp();
    }

    protected function callerLastSeenAt(): Attribute
    {
        return $this->microsecondTimestamp();
    }

    protected function calleeLastSeenAt(): Attribute
    {
        return $this->microsecondTimestamp();
    }

    private function microsecondTimestamp(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?CarbonImmutable => $value === null ? null : CarbonImmutable::instance(Date::parse($value)),
            set: static fn (mixed $value): ?string => $value === null
                ? null
                : ($value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : CarbonImmutable::parse($value))->format('Y-m-d H:i:s.u'),
        );
    }

    public function rating(): HasOne
    {
        return $this->hasOne(CallRating::class, 'call_session_id');
    }

    public function caller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caller_id');
    }

    public function callee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'callee_id');
    }

    public function gifts(): HasMany
    {
        return $this->hasMany(CallGift::class, 'call_session_id');
    }

    public function giftRequests(): HasMany
    {
        return $this->hasMany(CallGiftRequest::class, 'call_session_id');
    }

    /** Terminal calls (everything except ringing/ongoing) may be removed from a participant's history. */
    public function isTerminal(): bool
    {
        return ! $this->isActive();
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function isParticipant(User $user): bool
    {
        return (int) $user->getKey() === (int) $this->caller_id || (int) $user->getKey() === (int) $this->callee_id;
    }
}
