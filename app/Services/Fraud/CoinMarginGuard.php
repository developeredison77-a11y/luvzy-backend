<?php

declare(strict_types=1);

namespace App\Services\Fraud;

use App\Models\CoinPackage;
use App\Models\HostCallPlan;
use App\Services\Wallet\RevenueShareCalculator;
use Throwable;

/**
 * Coin-economy margin check (F7). Host share per coin = coin value x the highest host share of any active plan. Pack price
 * per coin = price / (coins + bonus) of the cheapest active pack. When the host share reaches the cheapest pack price, a
 * coin earns the company nothing (or less) at the best case for the buyer. Read-only: it only reports.
 */
final class CoinMarginGuard
{
    public function __construct(private readonly RevenueShareCalculator $calculator) {}

    /**
     * Margin of the saved settings, optionally with a proposed change applied on top.
     *
     * The host share is the highest commission_percentage of an active host plan (the proposed plan substituted for its saved row). Billing
     * only ever applies a plan's commission (call snapshot or the host's plan); the `finance.default_host_commission_percent` setting is never
     * read by billing, so it is deliberately not part of this check.
     *
     * @param  array{inr_per_coin?: string, plan?: array{id: int|null, commission: string, active: bool}, package?: array{id: int|null, coins: int, price_minor: int, active: bool}}  $proposed
     * @return array{negative: bool, host_share_per_coin_inr: float|null, cheapest_pack_per_coin_inr: float|null, max_host_share_percent: float|null, package_id: int|null}
     */
    public function evaluate(array $proposed = []): array
    {
        $none = ['negative' => false, 'host_share_per_coin_inr' => null, 'cheapest_pack_per_coin_inr' => null, 'max_host_share_percent' => null, 'package_id' => null];

        try {
            $coinValue = isset($proposed['inr_per_coin']) && is_numeric($proposed['inr_per_coin']) ? (float) $proposed['inr_per_coin'] : $this->calculator->coinValueMicroInr() / 1_000_000;
        } catch (Throwable) {
            return $none;
        }

        $commissions = HostCallPlan::query()->where('is_active', true)->get(['id', 'commission_percentage'])
            ->reject(static fn (HostCallPlan $plan): bool => isset($proposed['plan']['id']) && (int) $proposed['plan']['id'] === (int) $plan->id)
            ->map(static fn (HostCallPlan $plan): float => (float) $plan->commission_percentage)->all();
        if (isset($proposed['plan']) && $proposed['plan']['active']) {
            $commissions[] = (float) $proposed['plan']['commission'];
        }
        if ($commissions === []) {
            return $none;
        }
        $maxShare = max($commissions);

        $cheapest = null;
        $cheapestId = null;
        $packs = CoinPackage::query()->where('is_active', true)->get(['id', 'coin_amount', 'bonus_coins', 'price_minor'])
            ->reject(static fn (CoinPackage $pack): bool => isset($proposed['package']['id']) && (int) $proposed['package']['id'] === (int) $pack->id)
            ->map(static fn (CoinPackage $pack): array => ['id' => (int) $pack->id, 'coins' => (int) $pack->coin_amount + (int) $pack->bonus_coins, 'price_minor' => (int) $pack->price_minor])->all();
        if (isset($proposed['package']) && $proposed['package']['active']) {
            $packs[] = ['id' => (int) ($proposed['package']['id'] ?? 0) ?: null, 'coins' => $proposed['package']['coins'], 'price_minor' => $proposed['package']['price_minor']];
        }
        foreach ($packs as $pack) {
            if ($pack['coins'] < 1) {
                continue;
            }
            $perCoin = $pack['price_minor'] / 100 / $pack['coins'];
            if ($cheapest === null || $perCoin < $cheapest) {
                $cheapest = $perCoin;
                $cheapestId = $pack['id'];
            }
        }
        if ($cheapest === null) {
            return $none;
        }

        $hostShare = $coinValue * $maxShare / 100;

        return [
            'negative' => $hostShare >= $cheapest,
            'host_share_per_coin_inr' => round($hostShare, 6),
            'cheapest_pack_per_coin_inr' => round($cheapest, 6),
            'max_host_share_percent' => $maxShare,
            'package_id' => $cheapestId,
        ];
    }

    /**
     * Whether saving $proposed needs an explicit confirmation: the saved state (before) against the proposed state (after).
     * Only a margin that is negative after the save AND is new or worse than before counts; an unrelated save on an economy that
     * was already negative, or any save that keeps or improves the margin, never prompts. "Worse" = the gap (host share per coin
     * minus cheapest pack per coin) grows, i.e. a higher max share, a higher coin value or a cheaper pack per coin.
     *
     * @param  array<string, mixed>  $proposed
     * @return array{negative: bool, host_share_per_coin_inr: float|null, cheapest_pack_per_coin_inr: float|null, max_host_share_percent: float|null, package_id: int|null, needs_confirmation: bool}
     */
    public function assess(array $proposed): array
    {
        $after = $this->evaluate($proposed);
        $needs = false;
        if ($after['negative']) {
            $before = $this->evaluate();
            $needs = ! $before['negative']
                || ($after['host_share_per_coin_inr'] - $after['cheapest_pack_per_coin_inr']) - ($before['host_share_per_coin_inr'] - $before['cheapest_pack_per_coin_inr']) > 1e-9;
        }

        return $after + ['needs_confirmation' => $needs];
    }
}
