<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class WithdrawalRequest extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'requested_at' => 'immutable_datetime', 'suggested_payout_at' => 'immutable_datetime', 'reviewed_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'reviewed_by_admin_id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(WithdrawalStatusHistory::class)->latest();
    }

    public function payoutDetails(): HasOne
    {
        return $this->hasOne(WithdrawalPayoutDetails::class);
    }

    public function payoutAccount(): BelongsTo
    {
        return $this->belongsTo(HostPayoutAccount::class, 'payout_account_id');
    }
}
