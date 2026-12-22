<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Local testing helper: credits 1000 coins to every active boy through the wallet ledger (one ledger row each,
 * reference type `test_coin_grant`). Each run is a new grant, so running it twice gives 2000 coins.
 *
 * Run: php artisan db:seed --class=TestBoyCoinsSeeder
 * Never runs outside the local and testing environments.
 */
final class TestBoyCoinsSeeder extends Seeder
{
    public const COINS = 1000;

    public const REFERENCE_TYPE = 'test_coin_grant';

    public function __construct(private readonly MemberWalletService $wallets) {}

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Test coins can only be seeded in local or testing environments.');
        }

        $runId = Str::lower((string) Str::ulid());
        $credited = 0;

        User::query()
            ->where('status', 'active')
            ->whereHas('profile', fn ($query) => $query->where('account_type', 'boy'))
            ->orderBy('id')
            ->chunkById(200, function ($boys) use ($runId, &$credited): void {
                foreach ($boys as $boy) {
                    $wallet = $this->wallets->coinWallet($boy);
                    if (! $wallet->is_active) {
                        continue;
                    }
                    $this->wallets->credit($wallet, self::COINS, "test-coins-{$runId}-{$boy->getKey()}", self::REFERENCE_TYPE, $runId, 'Test coins for local testing');
                    $credited++;
                }
            });

        $this->command?->info('Credited '.self::COINS." coins to {$credited} active boys (grant {$runId}).");
    }
}
