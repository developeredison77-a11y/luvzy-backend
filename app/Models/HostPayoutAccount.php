<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class HostPayoutAccount extends Model
{
    // verification_status / verified_at are not mass-assignable: only an explicit, reviewed step may mark an account verified.
    protected $fillable = [
        'user_id', 'account_holder_name', 'bank_name', 'account_number',
        'account_number_last4', 'ifsc_code',
    ];

    protected function casts(): array
    {
        return [
            'account_holder_name' => 'encrypted',
            'bank_name' => 'encrypted',
            'account_number' => 'encrypted',
            'ifsc_code' => 'encrypted',
            'verified_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        self::updating(static function (HostPayoutAccount $account): void {
            if ($account->isDirty(['account_holder_name', 'bank_name', 'account_number', 'ifsc_code'])) {
                $account->verification_status = 'pending';
                $account->verified_at = null;
            }
        });
    }
}
