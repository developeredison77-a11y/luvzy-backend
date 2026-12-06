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

    /** Unpaid order closed by reconciliation. Never credited. */
    public const EXPIRED = 'expired';

    public const REFUNDED = 'refunded';

    public const PARTIALLY_REFUNDED = 'partially_refunded';

    /** `play_report_status` marker of an order made through the sideload test checkout: never reported to Google Play. */
    public const PLAY_REPORT_SIDELOAD_TEST = 'sideload_test';

    /** Statuses in which the coins were credited to the member. */
    public const CREDITED_STATUSES = [self::PAID, self::REFUNDED, self::PARTIALLY_REFUNDED];

    /** Never serialise the (encrypted) Google Play external transaction token. */
    protected $hidden = ['play_external_transaction_token'];

    protected $fillable = [
        'user_id', 'coin_package_id', 'package_name', 'package_code', 'coin_amount', 'bonus_coins', 'total_coins',
        'amount_minor', 'currency', 'idempotency_key', 'provider', 'status', 'mode', 'platform', 'play_external_transaction_token', 'play_report_status',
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
            'last_refund_at' => 'immutable_datetime',
            'play_external_transaction_token' => 'encrypted',
            'play_reported_at' => 'immutable_datetime',
            'reconciled_at' => 'immutable_datetime',
            'play_report_attempts' => 'integer',
            'reconcile_attempts' => 'integer',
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
