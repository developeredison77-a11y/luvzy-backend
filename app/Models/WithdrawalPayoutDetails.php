<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class WithdrawalPayoutDetails extends Model
{
    protected $fillable = [
        'withdrawal_request_id',
        'account_holder_name',
        'bank_name',
        'account_number',
        'ifsc_code',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'account_holder_name' => 'encrypted',
            'bank_name' => 'encrypted',
            'account_number' => 'encrypted',
            'ifsc_code' => 'encrypted',
            'is_demo' => 'boolean',
        ];
    }

    public function withdrawalRequest(): BelongsTo
    {
        return $this->belongsTo(WithdrawalRequest::class);
    }

    protected static function booted(): void
    {
        self::updating(static fn () => false);
        self::deleting(static fn () => false);
    }
}
