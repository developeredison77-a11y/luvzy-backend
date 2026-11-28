<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SpotlightBooking extends Model
{
    protected $fillable = ['reference', 'user_id', 'user_name_snapshot', 'gender_category', 'idempotency_key', 'package_code', 'day_count', 'coins_charged', 'pricing_snapshot', 'status', 'payment_status', 'debit_ledger_key', 'refund_ledger_key', 'cancelled_by_admin_id', 'cancellation_reason', 'cancelled_at'];

    protected function casts(): array
    {
        return ['day_count' => 'integer', 'coins_charged' => 'integer', 'pricing_snapshot' => 'array', 'cancelled_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function dates(): HasMany
    {
        return $this->hasMany(SpotlightBookingDate::class, 'booking_id')->orderBy('spotlight_date');
    }
}
