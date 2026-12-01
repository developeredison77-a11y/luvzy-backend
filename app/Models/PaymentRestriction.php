<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A temporary pause on new coin orders for one member (see PaymentRestrictionService). */
final class PaymentRestriction extends Model
{
    protected $fillable = [
        'user_id', 'rule', 'reason', 'starts_at', 'ends_at', 'lifted_at', 'lifted_by_admin_id', 'lift_reason', 'payment_alert_id',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'lifted_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  Builder<PaymentRestriction>  $query
     * @return Builder<PaymentRestriction>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('lifted_at')->where('starts_at', '<=', now())->where('ends_at', '>', now());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
