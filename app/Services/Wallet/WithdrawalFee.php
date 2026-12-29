<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\User;
use App\Services\Legal\HostTermsService;
use InvalidArgumentException;

/**
 * Service fee on a host withdrawal, in integer paise: fee = gross * basis points / 10000, rounded half-up to the paisa;
 * net = gross - fee - handling charge. The gross amount is what is reserved from the wallet; the fee only lowers what is
 * transferred to the host.
 */
final class WithdrawalFee
{
    private const BASIS_POINTS_SCALE = 10000;

    public function __construct(private readonly HostTermsService $hostTerms) {}

    /** @return array{gross: int, bps: int, fee: int, handling: int, net: int} */
    public static function quote(int $grossMinor, int $bps, int $handlingMinor): array
    {
        if ($grossMinor < 0 || $handlingMinor < 0 || $bps < 0 || $bps > self::BASIS_POINTS_SCALE) {
            throw new InvalidArgumentException('Invalid withdrawal fee input.');
        }
        $fee = intdiv($grossMinor * $bps + intdiv(self::BASIS_POINTS_SCALE, 2), self::BASIS_POINTS_SCALE);
        $net = $grossMinor - $fee - $handlingMinor;
        if ($net < 0) {
            throw new InvalidArgumentException('The withdrawal fee and handling charge exceed the amount.');
        }

        return ['gross' => $grossMinor, 'bps' => $bps, 'fee' => $fee, 'handling' => $handlingMinor, 'net' => $net];
    }

    /**
     * The rate and handling charge for this host now: zero unless the fee is switched on AND she accepted the Host
     * Terms version that first discloses the fee, or a later one.
     *
     * @return array{bps: int, handling: int}
     */
    public function ratesFor(User $host): array
    {
        $termsVersion = $this->feeTermsVersion();
        if (! config('earnings.withdrawal_service_fee.enabled') || $termsVersion === null || ! $this->hostTerms->hasAcceptedVersionAtLeast($host, $termsVersion)) {
            return ['bps' => 0, 'handling' => 0];
        }
        $rates = [
            'bps' => (int) config('earnings.withdrawal_service_fee.basis_points'),
            'handling' => (int) config('earnings.withdrawal_service_fee.handling_charge_minor'),
        ];
        // A misconfigured rate fails loudly here instead of looking like a problem with the host's amount.
        self::quote(0, $rates['bps'], 0);
        if ($rates['handling'] < 0) {
            throw new InvalidArgumentException('Invalid withdrawal handling charge.');
        }

        return $rates;
    }

    /** The first Host Terms version that discloses the fee; null (no fee) unless it is a real YYYY-MM-DD date. */
    private function feeTermsVersion(): ?string
    {
        $version = config('earnings.withdrawal_service_fee.terms_version');
        if (! is_string($version) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $version, $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $version : null;
    }

    /** @return array{gross: int, bps: int, fee: int, handling: int, net: int} */
    public function forHost(User $host, int $grossMinor): array
    {
        $rates = $this->ratesFor($host);

        return self::quote($grossMinor, $rates['bps'], $rates['handling']);
    }
}
