<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Auth\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A hashed phone number (PhoneNumber::fingerprint) that may not register again until `blocked_until`. */
final class AccountReregistrationBlock extends Model
{
    public const UPDATED_AT = null;

    public const REASON_VIOLATION = 'violation';

    public const REASON_AGE_RESTRICTED = 'age_restricted';

    protected $fillable = ['phone_hash', 'account_deletion_id', 'reason', 'blocked_until'];

    protected $hidden = ['phone_hash'];

    protected function casts(): array
    {
        return ['blocked_until' => 'immutable_datetime'];
    }

    public static function blocksPhone(string $phone): bool
    {
        return self::query()->active()->where('phone_hash', PhoneNumber::fingerprint($phone))->exists();
    }

    public function accountDeletion(): BelongsTo
    {
        return $this->belongsTo(AccountDeletion::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where($query->qualifyColumn('blocked_until'), '>', now());
    }
}
