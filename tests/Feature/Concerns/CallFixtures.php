<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\CallSession;
use App\Models\Gift;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\WalletAccount;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Database\Seeders\GiftCatalogSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * Shared setup for call tests. Seeded values: coin.inr_per_coin = 0.2 INR and the "friendly" plan
 * (audio 20, video 40 coins/min, 30% host share), so one video minute is 40 x 0.2 x 30% = 2.40 INR = 240 paise
 * and one audio minute is 20 x 0.2 x 30% = 1.20 INR = 120 paise.
 */
trait CallFixtures
{
    protected const APP_ID = '970CA35de60c44645bbae8a215061b33';

    protected const APP_CERTIFICATE = '5CFd2fd1755d40ecb72977518be15d3b';

    protected function bootCallFixtures(bool $agora = true): void
    {
        $this->actAsAppClient = true;
        // Noon in India (Asia/Kolkata) so earnings reports never straddle a local midnight while a test advances time.
        $this->travelTo(Carbon::parse('2026-11-19 06:30:00', 'UTC'));
        $this->seed([HostCallPlanSeeder::class, CoinRevenueSettingsSeeder::class, GiftCatalogSeeder::class]);
        config([
            'agora.app_id' => $agora ? self::APP_ID : null,
            'agora.app_certificate' => $agora ? self::APP_CERTIFICATE : null,
            'agora.token_ttl' => 3600,
            'agora.ring_timeout' => 45,
            'agora.heartbeat_interval' => 15,
            'agora.heartbeat_stale' => 60,
            // Synthetic readiness values; the local-only endpoint prevents real Agora requests.
            'agora.paid_enforcement_verified' => true,
            'agora.rest.customer_id' => 'fixture-customer',
            'agora.rest.customer_secret' => 'fixture-secret',
            'agora.rest.base_url' => 'http://127.0.0.1:9',
            'agora.ncs_secret' => 'fixture-ncs',
        ]);
    }

    protected function boy(int $coins = 0, array $attributes = []): User
    {
        $user = $this->person('boy', $attributes);
        if ($coins > 0) {
            $this->fund($user, $coins);
        }

        return $user;
    }

    /** An online, verified host who accepts both call types. Paid hosts use the seeded "friendly" plan. */
    protected function girl(bool $paid = true, array $attributes = []): User
    {
        $user = $this->person('girl', $attributes + [
            'presence_status' => 'online',
            // Recently active, as an online host is (see CalleeReachability); tests that age her use travelTo().
            'last_seen_at' => now(),
            'audio_call_enabled' => true,
            'video_call_enabled' => true,
            'profile_image_path' => 'profiles/test-host.jpg',
            'is_paid_host' => $paid,
            'host_call_plan_id' => $paid ? HostCallPlan::query()->where('slug', 'friendly')->value('id') : null,
        ]);

        return $user->fresh(['profile', 'hostCallPlan']);
    }

    protected function person(string $role, array $attributes = []): User
    {
        // A host has accepted the current Host Terms, as one must to use the app (see HostTermsAcceptanceTest for the lock).
        $user = $role === 'girl' ? User::factory()->acceptedHostTerms()->create() : User::factory()->create();
        $user->forceFill(array_merge(['status' => 'active', 'is_verified' => true], $attributes))->save();
        $user->profile()->create(['account_type' => $role, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user->fresh(['profile']);
    }

    protected function fund(User $user, int $coins): WalletAccount
    {
        $wallet = WalletAccount::query()->firstOrNew(['user_id' => $user->id, 'asset_type' => 'coins']);
        $wallet->forceFill(['unit_code' => 'COIN', 'is_active' => true, 'balance_units' => $coins])->save();

        return $wallet;
    }

    /** A catalog gift priced exactly `$coins` (one per price, created on first use). Prices of the seeded catalog are not reused. */
    protected function giftFor(int $coins, bool $active = true): Gift
    {
        return Gift::query()->firstOrCreate(
            ['code' => 'test-'.$coins],
            ['name' => 'Test gift '.$coins, 'coin_price' => $coins, 'is_active' => $active, 'display_order' => min(60000, 1000 + $coins)],
        );
    }

    protected function coinBalance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    protected function earningsBalance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'earnings')->value('balance_units');
    }

    protected function block(User $blocker, User $target): void
    {
        UserInteraction::query()->create(['user_id' => $blocker->id, 'target_user_id' => $target->id, 'type' => 'block']);
    }

    protected function profileKey(User $user): string
    {
        return rtrim(strtr(Crypt::encryptString((string) $user->getKey()), '+/', '-_'), '=');
    }

    /** @return array<string,mixed> */
    protected function startVideoCall(User $caller, User $callee, string $key = 'call-key-000001', string $type = 'video'): array
    {
        return $this->actingAs($caller)->postJson('/api/v1/calls', ['type' => $type, 'callee_id' => $callee->id, 'idempotency_key' => $key])
            ->assertSuccessful()->json('data');
    }

    /** Create and accept a call; returns the call row. */
    protected function answeredCall(User $caller, User $callee, string $type = 'video', string $key = 'call-key-000001'): CallSession
    {
        $id = $this->startVideoCall($caller, $callee, $key, $type)['call']['id'];
        $this->actingAs($callee)->postJson("/api/v1/calls/{$id}/accept")->assertOk();

        return CallSession::query()->findOrFail($id);
    }
}
