<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class WalletLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'wallet_account_id', 'direction', 'units', 'balance_after', 'idempotency_key',
        'reference_type', 'reference_id', 'admin_user_id', 'reason',
    ];

    protected function casts(): array
    {
        return ['units' => 'integer', 'balance_after' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    public function walletAccount(): BelongsTo
    {
        return $this->belongsTo(WalletAccount::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'admin_user_id');
    }

    protected static function booted(): void
    {
        self::updating(static fn () => false);
        self::deleting(static fn () => false);
    }
}
