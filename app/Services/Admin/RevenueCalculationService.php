<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\HostCallPlan;
use App\Services\Wallet\RevenueShareCalculator;
use Illuminate\Validation\ValidationException;

final class RevenueCalculationService
{
    public function __construct(
        private readonly CoinRevenueSettingsService $settings,
        private readonly RevenueShareCalculator $revenue,
    ) {}

    /** @return array<string, mixed> */
    public function preview(array $input): array
    {
        // Same coin value payouts use (saved value, or the Coin economy default).
        $coinRate = $this->revenue->coinValueMicroInr();
        $coins = (int) $input['coins'];
        $grossMicroInr = $this->safeMultiply($coins, $coinRate);
        $grossPaise = $this->roundedDivide($grossMicroInr, 10_000);
        $gateway = $this->settings->currentValue('gateway.razorpay');
        $gatewayFeePaise = null;
        $gatewayTaxPaise = null;
        if (is_array($gateway) && ($gateway['is_active'] ?? true)) {
            $feeRate = $this->decimalScaled((string) ($gateway['fee_percent'] ?? '0'), 4);
            $taxRate = $this->decimalScaled((string) ($gateway['fee_tax_percent'] ?? '0'), 2);
            $gatewayFeePaise = $this->safeAdd($this->roundedDivide($this->safeMultiply($grossPaise, $feeRate), 1_000_000), (int) ($gateway['fixed_fee_minor'] ?? 0));
            $gatewayTaxPaise = $this->roundedDivide($this->safeMultiply($gatewayFeePaise, $taxRate), 10_000);
        }

        $plan = HostCallPlan::query()->findOrFail((int) $input['plan_id']);
        $commissionPercent = (string) $plan->commission_percentage;
        $coinsPerMessage = (int) $plan->chat_coins_per_package;
        $messageLimit = (int) $plan->chat_message_limit;
        $type = (string) $input['interaction_type'];
        $units = (int) $input['units'];
        $expectedCoins = match ($type) {
            'chat' => intdiv($this->safeAdd($this->safeMultiply($units, $coinsPerMessage), $messageLimit - 1), $messageLimit),
            'audio' => $this->safeMultiply($units, (int) $plan->audio_coins_per_minute),
            'video' => $this->safeMultiply($units, (int) $plan->video_coins_per_minute),
        };

        $agora = $type === 'audio'
            ? $this->settings->currentValue('agora.audio.standard')
            : ($type === 'video' ? $this->settings->currentValue('agora.video.standard') : null);
        $agoraPaise = $type === 'chat' ? 0 : null;
        if (is_array($agora) && ($agora['is_configured'] ?? false)) {
            $unitCost = (int) ($agora['cost_minor_per_participant_minute'] ?? 0);
            $participants = (int) ($agora['billable_participants'] ?? 2);
            $exchangeRate = $this->decimalScaled((string) ($agora['inr_per_currency_unit'] ?? '1'), 6);
            $currencyDigits = (int) ($agora['currency_minor_digits'] ?? 2);
            $providerMinor = $this->safeMultiply($this->safeMultiply($units, $participants), $unitCost);
            $numerator = $this->safeMultiply($this->safeMultiply($providerMinor, $exchangeRate), 100);
            $denominator = $this->safeMultiply(1_000_000, 10 ** $currencyDigits);
            $agoraPaise = $this->roundedDivide($numerator, $denominator);
        }

        $taxPercent = $this->settings->currentValue('tax.customer_sale_percent');
        $taxBasis = $this->settings->currentValue('tax.customer_sale_basis');
        $taxRate = is_string($taxPercent) && $taxPercent !== '' ? $this->decimalScaled($taxPercent, 2) : null;
        $taxDenominator = $taxRate === null ? null : 10_000 + ($taxBasis === 'inclusive' ? $taxRate : 0);
        $saleTaxPaise = $taxRate !== null && $taxDenominator !== null && in_array($taxBasis, ['inclusive', 'exclusive'], true)
            ? $this->roundedDivide($this->safeMultiply($grossPaise, $taxRate), $taxDenominator)
            : null;
        $netRevenue = $taxBasis === 'inclusive' && $saleTaxPaise !== null ? $grossPaise - $saleTaxPaise : $grossPaise;
        $directCosts = $saleTaxPaise !== null && $agoraPaise !== null && $gatewayFeePaise !== null && $gatewayTaxPaise !== null
            ? $this->safeAdd($this->safeAdd($gatewayFeePaise, $gatewayTaxPaise), $agoraPaise)
            : null;
        $eligibleNet = $directCosts === null ? null : $this->safeDifference($netRevenue, $directCosts);
        // The host's share is exactly what is credited: her plan % of the coins' full value (RevenueShareCalculator).
        // Gateway, tax and Agora costs come out of the company's share.
        $commission = $this->revenue->split($coins, $commissionPercent, $coinRate)->hostPaise;
        $overhead = (int) ($input['allocated_overhead_minor'] ?? 0);

        return [
            'interaction_type' => $type,
            'host_plan' => ['id' => $plan->id, 'name' => $plan->name],
            'units' => $units,
            'coins' => $coins,
            'plan_coins' => $expectedCoins,
            'matches_plan_price' => $expectedCoins === $coins,
            'gross_equivalent_minor' => (string) $grossPaise,
            'gateway_fee_minor' => $gatewayFeePaise === null ? null : (string) $gatewayFeePaise,
            'gateway_tax_minor' => $gatewayTaxPaise === null ? null : (string) $gatewayTaxPaise,
            'sale_tax_minor' => $saleTaxPaise === null ? null : (string) $saleTaxPaise,
            'revenue_excluding_sale_tax_minor' => $saleTaxPaise === null ? null : (string) $netRevenue,
            'agora_cost_minor' => $agoraPaise === null ? null : (string) $agoraPaise,
            'direct_cost_minor' => $directCosts === null ? null : (string) $directCosts,
            'eligible_net_minor' => $eligibleNet === null ? null : (string) $eligibleNet,
            'host_commission_percent' => $commissionPercent,
            'host_earnings_minor' => (string) $commission,
            'company_share_minor' => (string) ($grossPaise - $commission),
            'platform_contribution_minor' => $eligibleNet === null ? null : (string) ($eligibleNet - $commission),
            'allocated_overhead_minor' => (string) $overhead,
            'estimated_operating_profit_minor' => $eligibleNet === null
                ? null
                : (string) $this->safeDifference($this->safeDifference($eligibleNet, $commission), $overhead),
            'classification' => 'estimate_only_coin_equivalent_not_realized_revenue',
            'missing_inputs' => array_values(array_filter([
                $saleTaxPaise === null ? 'Customer sale tax rate or inclusive/exclusive basis is missing.' : null,
                $agoraPaise === null ? 'Agora provider cost is not configured.' : null,
                $gatewayFeePaise === null ? 'Payment gateway fee is inactive or unavailable.' : null,
            ])),
        ];
    }

    public function coinAmountMinor(int $coins): ?int
    {
        return $this->roundedDivide($this->safeMultiply($coins, $this->revenue->coinValueMicroInr()), 10_000);
    }

    public function coinsPerInr(): ?string
    {
        $scaled = $this->revenue->coinValueMicroInr();
        $hundredths = $this->roundedDivide(100_000_000, $scaled);

        return intdiv($hundredths, 100).'.'.str_pad((string) ($hundredths % 100), 2, '0', STR_PAD_LEFT);
    }

    private function decimalScaled(string $value, int $scale): int
    {
        if (! preg_match('/^(0|[1-9]\d*)(?:\.(\d{1,'.$scale.'}))?$/', $value, $matches)) {
            throw ValidationException::withMessages(['settings' => 'A financial setting has invalid decimal precision.']);
        }
        $whole = (int) $matches[1];
        if ($whole > intdiv(PHP_INT_MAX, 10 ** $scale)) {
            throw ValidationException::withMessages(['settings' => 'A financial setting exceeds the supported calculation range.']);
        }
        $fraction = (int) str_pad($matches[2] ?? '', $scale, '0');

        return $whole * (10 ** $scale) + $fraction;
    }

    private function safeMultiply(int $left, int $right): int
    {
        if ($left < 0 || $right < 0 || ($left !== 0 && $right > intdiv(PHP_INT_MAX, $left))) {
            throw ValidationException::withMessages(['calculation' => 'The preview exceeds the supported calculation range.']);
        }

        return $left * $right;
    }

    private function safeAdd(int $left, int $right): int
    {
        if ($left < 0 || $right < 0 || $right > PHP_INT_MAX - $left) {
            throw ValidationException::withMessages(['calculation' => 'The preview exceeds the supported calculation range.']);
        }

        return $left + $right;
    }

    private function safeDifference(int $left, int $right): int
    {
        if ($right > 0 && $left < PHP_INT_MIN + $right) {
            throw ValidationException::withMessages(['calculation' => 'The preview exceeds the supported calculation range.']);
        }

        return $left - $right;
    }

    private function roundedDivide(int $numerator, int $denominator): int
    {
        if ($numerator < 0 || $denominator < 1) {
            throw ValidationException::withMessages(['calculation' => 'A financial calculation input is invalid.']);
        }
        $quotient = intdiv($numerator, $denominator);

        return $numerator % $denominator >= intdiv($denominator, 2) + ($denominator % 2) ? $quotient + 1 : $quotient;
    }
}
