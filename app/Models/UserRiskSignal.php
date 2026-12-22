<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Keyed hash (HMAC) of a sign-up or payment attribute. The raw value is never stored. */
final class UserRiskSignal extends Model
{
    public $timestamps = false;

    public const SIGNUP_IP = 'signup_ip';

    public const DEVICE = 'device';

    public const PAY_VPA = 'pay_vpa';

    public const PAY_CONTACT = 'pay_contact';

    public const PAY_EMAIL = 'pay_email';

    /** Written only by UserRiskSignalRecorder with forceFill. */
    protected $fillable = [];

    protected $hidden = ['value_hmac'];

    protected function casts(): array
    {
        return ['first_seen_at' => 'immutable_datetime', 'last_seen_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function coinPurchase(): BelongsTo
    {
        return $this->belongsTo(CoinPurchase::class);
    }
}
