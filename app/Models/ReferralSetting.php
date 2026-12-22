<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Single-row (id 1) referral programme settings. threshold_minor and reward_coins are not editable from the admin UI. */
final class ReferralSetting extends Model
{
    public const ROW_ID = 1;

    protected $fillable = ['rewards_enabled', 'monthly_cap', 'lifetime_cap', 'hold_on_strong_risk'];

    protected function casts(): array
    {
        return [
            'rewards_enabled' => 'boolean',
            'threshold_minor' => 'integer',
            'reward_coins' => 'integer',
            'monthly_cap' => 'integer',
            'lifetime_cap' => 'integer',
            'hold_on_strong_risk' => 'boolean',
        ];
    }

    public static function current(): self
    {
        $row = self::query()->find(self::ROW_ID);
        if ($row !== null) {
            return $row;
        }

        // The migration seeds this row; if it is missing, recreate it with the real defaults (never with null columns).
        self::query()->insertOrIgnore([
            'id' => self::ROW_ID,
            'rewards_enabled' => true,
            'threshold_minor' => 50000,
            'reward_coins' => 500,
            'monthly_cap' => 20,
            'lifetime_cap' => null,
            'hold_on_strong_risk' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return self::query()->findOrFail(self::ROW_ID);
    }

    public function updatedByAdmin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'updated_by_admin_id');
    }
}
