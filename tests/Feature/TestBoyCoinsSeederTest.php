<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\TestBoyCoinsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class TestBoyCoinsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_credits_1000_coins_to_every_active_boy_through_the_ledger(): void
    {
        $wallets = app(MemberWalletService::class);
        $boy = $this->member('boy');
        $richBoy = $this->member('boy');
        $wallets->credit($wallets->coinWallet($richBoy), 250, 'seed-test-existing', 'test', 'x', 'Existing coins');
        $girl = $this->member('girl');
        $blockedBoy = $this->member('boy', 'blocked');

        $this->seed(TestBoyCoinsSeeder::class);

        $this->assertSame(1000, $wallets->balance($boy));
        $this->assertSame(1250, $wallets->balance($richBoy));
        $this->assertSame(0, $wallets->balance($girl));
        $this->assertSame(0, $wallets->balance($blockedBoy));
        $grants = WalletLedgerEntry::query()->where('reference_type', TestBoyCoinsSeeder::REFERENCE_TYPE)->get();
        $this->assertCount(2, $grants);
        $this->assertTrue($grants->every(fn (WalletLedgerEntry $entry): bool => $entry->direction === 'credit' && (int) $entry->units === 1000));

        // Each run is a new grant.
        $this->seed(TestBoyCoinsSeeder::class);
        $this->assertSame(2000, $wallets->balance($boy));
        $this->assertSame(4, WalletLedgerEntry::query()->where('reference_type', TestBoyCoinsSeeder::REFERENCE_TYPE)->count());
    }

    public function test_it_refuses_to_run_outside_local_and_testing(): void
    {
        $boy = $this->member('boy');
        $this->app['env'] = 'production';

        try {
            app(TestBoyCoinsSeeder::class)->run();
            $this->fail('The seeder ran in production.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('local or testing', $exception->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(0, app(MemberWalletService::class)->balance($boy));
    }

    private function member(string $type, string $status = 'active'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => $status])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user;
    }
}
