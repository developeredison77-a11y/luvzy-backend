<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Admin-initiated Razorpay refund request. Coins are clawed back by the `refund.processed` webhook, not here.
 * The local row id travels to Razorpay as `notes.local_refund_id` so the webhooks resolve this row even when the
 * gateway response (and therefore `provider_refund_id`) was lost.
 */
final class CoinPurchaseRefund extends Model
{
    /** Reserved locally; the gateway call is in flight (or crashed mid-call). */
    public const CREATING = 'creating';

    /** Razorpay accepted the refund; waiting for / already covered by the `refund.processed` webhook. */
    public const REQUESTED = 'requested';

    /** The `refund.processed` webhook was applied to the purchase (coins clawed back); the amount is no longer reserved. */
    public const PROCESSED = 'processed';

    /** Razorpay definitively rejected the request; the reserved amount is released. */
    public const FAILED = 'failed';

    /** The gateway outcome could not be determined (timeout). The amount stays reserved until verified. */
    public const UNKNOWN = 'unknown';

    /** Written only by the refund service from validated values, never straight from request input. */
    protected $fillable = [
        'coin_purchase_id', 'admin_user_id', 'idempotency_key', 'amount_minor', 'reason', 'status',
        'provider_refund_id', 'provider_status', 'failure_message', 'coins_held', 'hold_released_at',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'coins_held' => 'integer', 'hold_released_at' => 'datetime'];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(CoinPurchase::class, 'coin_purchase_id');
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'admin_user_id');
    }

    /** True once the webhook processor recorded this Razorpay refund on the purchase. */
    public function isApplied(CoinPurchase $purchase): bool
    {
        return $this->provider_refund_id !== null
            && in_array($this->provider_refund_id, $purchase->applied_refund_ids ?? [], true);
    }

    /** Whether this refund still holds back part of the purchase's refundable amount. */
    public function isReserved(CoinPurchase $purchase): bool
    {
        return match ($this->status) {
            self::CREATING, self::UNKNOWN => true,
            self::REQUESTED => ! $this->isApplied($purchase),
            default => false,
        };
    }

    /** Display state: failed | processing (in flight) | unknown | pending_webhook | processed. */
    public function displayState(CoinPurchase $purchase): string
    {
        return match ($this->status) {
            self::FAILED => 'failed',
            self::PROCESSED => 'processed',
            self::CREATING => 'processing',
            self::UNKNOWN => 'unknown',
            default => $this->isApplied($purchase) ? 'processed' : 'pending_webhook',
        };
    }
}
