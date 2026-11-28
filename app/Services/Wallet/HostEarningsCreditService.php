<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\User;
use App\Models\WalletLedgerEntry;
use Illuminate\Support\Facades\DB;

/**
 * Credits a host's INR earnings wallet for coins a member spent on that host. The amount always comes from
 * RevenueShareCalculator (the single revenue-split formula for chat packs, audio and video calls).
 */
final class HostEarningsCreditService
{
    public function __construct(
        private readonly MemberWalletService $wallets,
        private readonly RevenueShareCalculator $revenue,
    ) {}

    /** Coin value in force now, in micro-INR (see RevenueShareCalculator::coinValueMicroInr). */
    public function coinValueMicroInr(): int
    {
        return $this->revenue->coinValueMicroInr();
    }

    /** Host share in paise for spent coins (RevenueShareCalculator::split()->hostPaise). */
    public function earningsPaise(int $coins, string $commissionPercent, ?int $coinValueMicroInr = null): int
    {
        return $this->revenue->split($coins, $commissionPercent, $coinValueMicroInr)->hostPaise;
    }

    /** Credit the host's earnings wallet; returns null when nothing is owed (zero amount). */
    public function credit(User|int $host, int $paise, string $idempotencyKey, string $referenceType, string $referenceId, string $reason): ?WalletLedgerEntry
    {
        if ($paise < 1) {
            return null;
        }

        return DB::transaction(function () use ($host, $paise, $idempotencyKey, $referenceType, $referenceId, $reason): WalletLedgerEntry {
            $wallet = $this->wallets->earningsWallet($host, true);
            $entry = $this->wallets->credit($wallet, $paise, $idempotencyKey, $referenceType, $referenceId, $reason);
            app(CallEarningsReceivableService::class)->collect($wallet);

            return $entry;
        });
    }
}
