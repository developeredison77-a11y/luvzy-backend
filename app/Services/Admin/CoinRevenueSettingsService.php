<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\CoinRevenueSettingRevision;
use App\Models\OperationalExpense;
use App\Services\Wallet\EarningsMaturationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class CoinRevenueSettingsService
{
    public function currentRevision(string $key, ?Carbon $at = null): ?CoinRevenueSettingRevision
    {
        $revision = $this->latestRevision($key, $at);

        return $revision?->is_active ? $revision : null;
    }

    /** @var array<string, CoinRevenueSettingRevision|null>|null Current revision per key while a memoized() scope is open; null outside one. */
    private static ?array $currentRevisions = null;

    /**
     * Runs $work with the current revision of each setting read once (shared by every service instance). Opt-in per
     * request: outside this scope every read still hits the database, so direct writes elsewhere are never stale.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function memoized(callable $work): mixed
    {
        $outer = self::$currentRevisions !== null;
        self::$currentRevisions ??= [];
        try {
            return $work();
        } finally {
            if (! $outer) {
                self::$currentRevisions = null;
            }
        }
    }

    public function latestRevision(string $key, ?Carbon $at = null): ?CoinRevenueSettingRevision
    {
        if ($at === null && self::$currentRevisions !== null && array_key_exists($key, self::$currentRevisions)) {
            return self::$currentRevisions[$key];
        }
        $revision = CoinRevenueSettingRevision::query()
            ->where('setting_key', $key)
            ->where('effective_from', '<=', $at ?? now())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
        if ($at === null && self::$currentRevisions !== null) {
            self::$currentRevisions[$key] = $revision;
        }

        return $revision;
    }

    public function currentValue(string $key, mixed $default = null, ?Carbon $at = null): mixed
    {
        $revision = $this->currentRevision($key, $at);

        return $revision ? $this->decode($revision) : $default;
    }

    public function decode(CoinRevenueSettingRevision $revision): mixed
    {
        return $revision->data_type === 'json'
            ? json_decode((string) $revision->setting_value, true, 512, JSON_THROW_ON_ERROR)
            : $revision->setting_value;
    }

    /** @param array<string, mixed>|string|int|null $value */
    public function record(string $key, string $category, mixed $value, string $type, Carbon $effectiveFrom, bool $active, int $adminId, string $reason): CoinRevenueSettingRevision
    {
        $encoded = $type === 'json'
            ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
            : ($value === null ? null : (string) $value);

        if (self::$currentRevisions !== null) {
            self::$currentRevisions = [];
        }

        return CoinRevenueSettingRevision::query()->create([
            'setting_key' => $key,
            'category' => $category,
            'setting_value' => $encoded,
            'data_type' => $type,
            'effective_from' => $effectiveFrom,
            'is_active' => $active,
            'updated_by_admin_id' => $adminId,
            'change_reason' => $reason,
        ]);
    }

    /** @return array<string, mixed> */
    public function financialSettings(): array
    {
        return [
            'currency' => $this->currentValue('finance.currency', 'INR'),
            'inr_per_coin' => $this->currentValue('coin.inr_per_coin'),
            'gateway_razorpay' => $this->currentValue('gateway.razorpay'),
            'default_host_commission_percent' => $this->currentValue('finance.default_host_commission_percent'),
            'minimum_settlement_minor' => $this->currentValue('finance.minimum_settlement_minor'),
            'earnings_hold_days' => app(EarningsMaturationService::class)->holdDays(),
            'sale_tax_percent' => $this->currentValue('tax.customer_sale_percent'),
            'sale_tax_basis' => $this->currentValue('tax.customer_sale_basis'),
            'agora_audio' => $this->currentValue('agora.audio.standard'),
            'agora_video' => $this->currentValue('agora.video.standard'),
        ];
    }

    /** @return Collection<int, OperationalExpense> */
    public function expenses(): Collection
    {
        return OperationalExpense::query()->latest('period_start')->latest('id')->limit(100)->get();
    }
}
