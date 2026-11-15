<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class WebsiteLoginOtpChallenge extends Model
{
    protected $fillable = ['id', 'user_id', 'purpose', 'phone_hash', 'code_hash', 'attempts', 'expires_at', 'consumed_at', 'verified_at', 'registration_token_hash', 'registration_attempts'];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'verified_at' => 'datetime',
            'registration_attempts' => 'integer',
        ];
    }
}
