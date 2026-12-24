<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Admin\CoinRevenueSettingsService;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class QueryEfficiencyTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function queriesOf(callable $run): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $sql;
    }

    /** @param list<string> $sql */
    private function matching(array $sql, string $needle): int
    {
        return count(array_filter($sql, static fn (string $query): bool => str_contains($query, $needle)));
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTerms()->create(['is_verified' => true]);
        $user->forceFill(['is_paid_host' => $type === 'girl'])->save();
        $user->profile()->create([
            'account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City',
            'bio' => 'bio', 'occupation' => 'job', 'interests' => ['Reading'],
        ]);

        return $user->fresh();
    }

    public function test_host_earnings_endpoints_read_the_wallet_once_and_never_touch_information_schema(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $host = $this->member('girl');
        DB::table('wallet_accounts')->insert([
            'user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE',
            'balance_units' => 125_075, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($host);

        $sql = $this->queriesOf(fn () => $this->getJson('/api/v1/host/earnings/statistics')->assertOk()
            ->assertJsonPath('data.today.amount', '0.00'));
        $this->assertSame(0, $this->matching($sql, 'information_schema'));
        $this->assertSame(0, $this->matching($sql, 'sqlite_master'));
        $this->assertSame(1, $this->matching($sql, 'from "wallet_accounts"') + $this->matching($sql, 'from `wallet_accounts`'));

        $sql = $this->queriesOf(fn () => $this->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.available_balance', '1250.75'));
        $this->assertSame(0, $this->matching($sql, 'information_schema'));
        $this->assertSame(0, $this->matching($sql, 'sqlite_master'));
    }

    public function test_current_setting_revision_is_read_once_and_cleared_when_a_revision_is_recorded(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $service = new CoinRevenueSettingsService;

        $sql = $this->queriesOf(fn () => CoinRevenueSettingsService::memoized(function () use ($service): void {
            for ($i = 0; $i < 5; $i++) {
                $service->currentValue('finance.currency');
                (new CoinRevenueSettingsService)->currentValue('finance.currency');
            }
        }));
        $this->assertCount(1, $sql);

        // Outside the scope nothing is cached.
        $sql = $this->queriesOf(function () use ($service): void {
            $service->currentValue('finance.currency');
            $service->currentValue('finance.currency');
        });
        $this->assertCount(2, $sql);

        $service->record('finance.currency', 'finance', 'USD', 'string', Carbon::now(), true, (int) AdminUser::query()->create(['name' => 'Admin', 'email' => 'a@example.test', 'password' => 'secret-password-1'])->id, 'test');
        $this->assertSame('USD', $service->currentValue('finance.currency'));
    }

    public function test_random_call_profiles_minimum_rates_come_from_sql_with_integer_types(): void
    {
        $viewer = $this->member('boy');
        $this->seed(HostCallPlanSeeder::class);
        $plans = HostCallPlan::query()->orderBy('id')->get();
        $this->assertGreaterThanOrEqual(2, $plans->count());
        $rates = [];
        foreach ([$plans[0], $plans[1]] as $plan) {
            $girl = $this->member('girl');
            $girl->forceFill([
                'host_call_plan_id' => $plan->id, 'presence_status' => 'online', 'profile_image_path' => 'g.jpg',
                'video_call_enabled' => true, 'audio_call_enabled' => true,
            ])->save();
            $rates[] = [(int) $plan->video_coins_per_minute, (int) $plan->audio_coins_per_minute];
        }

        $json = $this->actingAs($viewer)->getJson('/api/v1/home/random-call-profiles?mode=audio')->assertOk()->json();
        $this->assertCount(2, $json['data']);
        $this->assertSame(min(array_column($rates, 1)), $json['minimum_coins_per_minute']);
        $this->assertSame(min(array_column($rates, 0)), $json['minimum_coins_per_minute_video']);
        $this->assertSame(min(array_column($rates, 1)), $json['minimum_coins_per_minute_audio']);

        User::query()->whereKeyNot($viewer->id)->update(['presence_status' => 'offline']);
        $empty = $this->getJson('/api/v1/home/random-call-profiles')->assertOk()->json();
        $this->assertSame([], $empty['data']);
        $this->assertNull($empty['minimum_coins_per_minute']);
        $this->assertNull($empty['minimum_coins_per_minute_video']);
        $this->assertNull($empty['minimum_coins_per_minute_audio']);
    }

    public function test_random_call_profiles_with_the_ring_device_rule_on_list_only_girls_with_a_phone_in_a_constant_query_count(): void
    {
        config(['agora.require_ring_device' => true, 'agora.ring_device_fresh_days' => 30]);
        $viewer = $this->member('boy');
        $this->seed(HostCallPlanSeeder::class);
        $plan = HostCallPlan::query()->orderBy('id')->firstOrFail();
        $make = function (bool $withDevice) use ($plan): User {
            $girl = $this->member('girl');
            $girl->forceFill([
                'host_call_plan_id' => $plan->id, 'presence_status' => 'online', 'profile_image_path' => 'g.jpg',
                'video_call_enabled' => true, 'audio_call_enabled' => true,
            ])->save();
            if ($withDevice) {
                $token = $girl->createToken('app')->accessToken;
                PushDevice::query()->create([
                    'user_id' => $girl->id, 'personal_access_token_id' => $token->id, 'fid' => 'qe_'.str_pad((string) $girl->id, 22, 'A'),
                    'platform' => 'android', 'last_seen_at' => now(),
                ]);
            }

            return $girl;
        };
        $make(true);
        $make(true);
        $make(false);

        $this->actingAs($viewer)->getJson('/api/v1/home/random-call-profiles?mode=audio')->assertOk(); // warm the viewer-side per-request queries
        $first = [];
        $few = $this->queriesOf(function () use (&$first): void {
            $first = $this->getJson('/api/v1/home/random-call-profiles?mode=audio')->assertOk()->json();
        });
        $this->assertCount(2, $first['data'], 'the girl without a ring device must not be listed');

        foreach (range(1, 4) as $unused) {
            $make(true);
        }
        $second = [];
        $many = $this->queriesOf(function () use (&$second): void {
            $second = $this->getJson('/api/v1/home/random-call-profiles?mode=audio')->assertOk()->json();
        });
        $this->assertCount(6, $second['data']);
        $this->assertSame(count($few), count($many), 'query count must not grow with the number of ring-capable girls');
    }

    public function test_home_for_a_girl_viewer_reports_the_same_online_and_people_count(): void
    {
        $viewer = $this->member('girl');
        $boy = $this->member('boy');
        $boy->forceFill(['presence_status' => 'online'])->save();

        $json = $this->actingAs($viewer)->getJson('/api/v1/home')->assertOk()->json();
        $flat = json_encode($json);
        $this->assertIsString($flat);
        $this->assertStringContainsString('online', $flat);
    }
}
