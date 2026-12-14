<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\GiftImage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A gift sent during a paid call. Written only by CallGiftService. */
final class CallGift extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'call_session_id', 'sender_user_id', 'recipient_user_id', 'call_gift_request_id', 'coins', 'host_paise',
        'idempotency_key', 'debit_ledger_entry_id', 'earning_ledger_entry_id', 'gift_id', 'gift_name', 'gift_image_path',
    ];

    protected function casts(): array
    {
        return [
            'coins' => 'integer',
            'host_paise' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function call(): BelongsTo
    {
        return $this->belongsTo(CallSession::class, 'call_session_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CallGiftRequest::class, 'call_gift_request_id');
    }

    /** The frozen gift name; rows from before the catalog show "Coins gift". */
    public function displayName(): string
    {
        return $this->gift_name ?? 'Coins gift';
    }

    public function imageUrl(): ?string
    {
        return GiftImage::url($this->gift_image_path);
    }
}
