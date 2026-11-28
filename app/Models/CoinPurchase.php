<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CoinPurchase extends Model
{
    public const CREATED = 'created';

    public const PROCESSING = 'processing';

    public const PAID = 'paid';

    public const FAILED = 'failed';

    public const REFUNDED = 'refunded';

    public const PARTIALLY_REFUNDED = 'partially_refunded';

    /** Statuses in which the coins were credited to the member. */
    public const CREDITED_STATUSES = [self::PAID, self::REFUNDED, self::PARTIALLY_REFUNDED];

    protected $fillable = [
        'user_id', 'coin_package_id', 'package_name', 'package_code', 'coin_amount', 'bonus_coins', 'total_coins',
        'amount_minor', 'currency', 'idempotency_key', 'provider', 'status',
    ];

    protected function casts(): array
    {
        return [
            'coin_amount' => 'integer',
            'bonus_coins' => 'integer',
            'total_coins' => 'integer',
            'amount_minor' => 'integer',
            'refunded_minor' => 'integer',
            'coins_clawed_back' => 'integer',
            'clawback_shortfall' => 'integer',
            'applied_refund_ids' => 'array',
            'duplicate_payment_ids' => 'array',
            'paid_at' => 'immutable_datetime',
            'disputed_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(CoinPackage::class, 'coin_package_id');
    }

    public function isCredited(): bool
    {
        return in_array($this->status, self::CREDITED_STATUSES, true);
    }
}
