<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PaymentWebhookEvent extends Model
{
    protected $fillable = ['provider', 'event_id', 'body_sha256', 'event_type', 'payload', 'coin_purchase_id', 'order_id', 'payment_id', 'refund_id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'attempts' => 'integer',
            'coin_purchase_id' => 'integer',
        ];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(CoinPurchase::class, 'coin_purchase_id');
    }
}
