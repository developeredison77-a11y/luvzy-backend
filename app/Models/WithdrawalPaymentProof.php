<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only evidence that an admin transferred a payout. The file lives on a private disk. */
final class WithdrawalPaymentProof extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [];

    protected $hidden = ['disk', 'path'];

    protected function casts(): array
    {
        return ['withdrawal_request_id' => 'integer', 'uploaded_by_admin_id' => 'integer', 'size_bytes' => 'integer', 'width' => 'integer', 'height' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    public function withdrawalRequest(): BelongsTo
    {
        return $this->belongsTo(WithdrawalRequest::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'uploaded_by_admin_id');
    }

    protected static function booted(): void
    {
        self::updating(static fn () => false);
        self::deleting(static fn () => false);
    }
}
