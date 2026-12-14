<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\GiftImage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A host's request for a gift during a paid call. Written only by CallGiftService. */
final class CallGiftRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    /** Expiry and cooldown are judged to the microsecond, so dates are written with fractional seconds. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'call_session_id', 'requested_by_user_id', 'coins', 'status', 'expires_at', 'responded_at', 'call_gift_id',
        'gift_id', 'gift_name', 'gift_image_path',
    ];

    protected function casts(): array
    {
        return [
            'coins' => 'integer',
            'expires_at' => 'immutable_datetime',
            'responded_at' => 'immutable_datetime',
        ];
    }

    public function call(): BelongsTo
    {
        return $this->belongsTo(CallSession::class, 'call_session_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function gift(): BelongsTo
    {
        return $this->belongsTo(CallGift::class, 'call_gift_id');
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
