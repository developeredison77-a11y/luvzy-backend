<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One OTP SMS attempt. Holds a phone fingerprint and the last 4 digits only, never the code or the full number. */
final class SmsSendLog extends Model
{
    protected $table = 'sms_send_logs';

    protected $fillable = [
        'provider', 'purpose', 'request_id', 'phone_hash', 'phone_last4', 'status', 'http_status', 'provider_status',
        'provider_message', 'cost', 'currency', 'delivery_status', 'delivery_raw_status', 'delivery_description',
        'delivery_failed_reason', 'delivery_reported_at', 'delivery_received_at',
    ];

    protected $hidden = ['phone_hash'];

    protected function casts(): array
    {
        return [
            'http_status' => 'integer',
            'cost' => 'float',
            'delivery_reported_at' => 'immutable_datetime',
            'delivery_received_at' => 'immutable_datetime',
        ];
    }
}
