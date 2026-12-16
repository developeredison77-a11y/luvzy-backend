<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Admin\PlatformEarningsService;
use App\Services\Wallet\RevenueShareCalculator;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class AdminQueryReductionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AdminAccessSeeder::class, HostCallPlanSeeder::class]);
    }

    private function loginAsSuperAdmin(): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Query Admin', 'email' => 'query@example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }

    private function queryCount(string $url): int
    {
        // Warm the permission memo path once, then count a clean request.
        $this->get($url)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    public function test_audit_trend_ignores_rows_outside_the_default_window_and_buckets_match(): void
    {
        $admin = $this->loginAsSuperAdmin();
        $make = static fn (string $result, Carbon $at): bool => DB::table('admin_audit_logs')->insert([
            'admin_user_id' => $admin->id, 'action' => 'users.suspend', 'subject_type' => 'App\\Models\\User', 'subject_id' => '1',
            'result' => $result, 'created_at' => $at,
        ]);
        $make('succeeded', now()->subDays(13)->startOfDay());
        $make('failed', now()->subDays(13)->endOfDay());
        $make('succeeded', now()->subDays(14)->endOfDay());
        $make('denied', now());
        $make('denied', now()->subDays(400));

        $this->get('/admin/audit-logs')->assertOk()->assertInertia(function ($page): void {
            $page->where('analytics.trend.0.date', now()->subDays(13)->toDateString())
                ->where('analytics.trend.0.succeeded', 1)
                ->where('analytics.trend.0.failed', 1)
                ->where('analytics.trend.13.date', now()->toDateString())
                ->where('analytics.trend.13.denied', 1)
                ->has('analytics.trend', 14)
                // Summary still spans every row, as before.
                ->where('analytics.summary', ['succeeded' => 3, 'failed' => 1, 'denied' => 2]);
        });
    }

    public function test_story_show_loads_counts_in_the_main_query(): void
    {
        $this->loginAsSuperAdmin();
        $story = Story::query()->create(['user_id' => User::factory()->create()->id, 'media_type' => 'image', 'media_path' => 'website/stories/x.jpg']);

        $this->get('/admin/stories/'.$story->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('story.reportsCount', 0)->where('story.viewsCount', 0)
            ->where('story.reactionsCount', 0)->where('story.commentsCount', 0));
        $this->assertLessThanOrEqual(16, $this->queryCount('/admin/stories/'.$story->id)); // was 18, before loadCount
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/admin/stories/'.$story->id);
        $countQueries = array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'as aggregate') && preg_match('/story_(reports|reactions|comments|views).* where .story_id. =/', $q['query']) === 1);
        DB::disableQueryLog();
        $this->assertCount(0, $countQueries, 'story counts must come from loadCount subqueries, not separate COUNT queries');
    }

    public function test_user_details_aggregates_match_row_level_values_with_few_queries(): void
    {
        $this->loginAsSuperAdmin();
        $plan = DB::table('host_call_plans')->where('slug', 'friendly')->first();
        $girl = $this->member('girl', ['host_call_plan_id' => $plan->id, 'host_plan_selected_at' => now()]);
        $boy = $this->member('boy');
        $callIds = [];
        foreach ([[$boy->id, $girl->id, 3, 120, 1680, true], [$girl->id, $boy->id, 2, 50, 900, false], [$boy->id, $girl->id, 0, 0, 0, false]] as $i => [$caller, $callee, $minutes, $coins, $paise, $answered]) {
            $callIds[] = DB::table('call_sessions')->insertGetId([
                'caller_id' => $caller, 'callee_id' => $callee, 'type' => 'video', 'mode' => 'paid', 'status' => 'ended', 'channel_name' => 'c'.$i,
                'idempotency_key' => 'qr-call-'.$i, 'rate_coins_per_minute' => 40, 'is_billable' => true, 'billed_minutes' => $minutes,
                'coins_charged' => $coins, 'host_earnings_paise' => $paise, 'answered_at' => $answered ? now()->subMinutes(5) : null,
                'created_at' => now()->subMinutes(10 - $i), 'updated_at' => now(),
            ]);
        }
        foreach ([5, 5, 3, 1] as $i => $stars) {
            $sessionId = DB::table('call_sessions')->insertGetId([
                'caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'paid', 'status' => 'ended', 'channel_name' => 'r'.$i,
                'idempotency_key' => 'qr-rate-'.$i, 'rate_coins_per_minute' => 40, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('call_ratings')->insert(['call_session_id' => $sessionId, 'rater_user_id' => $boy->id, 'rated_user_id' => $girl->id, 'stars' => $stars, 'skipped' => false, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->get('/admin/users/'.$girl->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('details.calls.count', 7)
            ->where('details.calls.answeredCount', 1)
            ->where('details.calls.billedMinutes', 5)
            ->where('details.calls.coinsSpent', 50)
            ->where('details.calls.earningsPaise', 1680)
            ->where('details.calls.ratings.count', 4)
            ->where('details.calls.ratings.distribution', [1 => 1, 2 => 0, 3 => 1, 4 => 0, 5 => 2])
            // Coin purchases are boys-only data: a girl's page carries none.
            ->where('details.payments', null)
            ->where('details.withdrawals.count', 0)
            ->where('details.withdrawals.paidMinor', 0));
        // Was about 74 before the conditional aggregates (payments 5->1, withdrawals 3->1, calls 5->1, ratings 6->2).
        $this->assertLessThanOrEqual(64, $this->queryCount('/admin/users/'.$girl->id));
    }

    public function test_platform_earnings_reversals_aggregate_to_the_same_integers_as_row_level_math(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $sessions = [];
        foreach ([1250000, 1250000, null, 900000] as $i => $value) {
            $sessions[] = DB::table('call_sessions')->insertGetId([
                'caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'paid', 'status' => 'ended', 'channel_name' => 'p'.$i,
                'idempotency_key' => 'qr-pe-'.$i, 'rate_coins_per_minute' => 40, 'coin_value_micro_inr' => $value, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $rows = [[$sessions[0], 1, 37, 100], [$sessions[0], 2, 37, 100], [$sessions[1], 1, 37, 100], [$sessions[2], 1, 11, 70], [$sessions[3], 1, 41, 130], [$sessions[3], 2, 13, 20]];
        foreach ($rows as [$session, $minute, $coins, $hostPaise]) {
            DB::table('call_minute_reversals')->insert(['call_session_id' => $session, 'host_user_id' => $girl->id, 'minute' => $minute, 'coins' => $coins, 'host_paise' => $hostPaise, 'created_at' => now()]);
        }
        $values = [1250000, 1250000, null, 900000];
        $calculator = app(RevenueShareCalculator::class);
        $expectedTotal = 0;
        $expectedHost = 0;
        foreach ($rows as [$session, , $coins, $hostPaise]) {
            $expectedHost -= $hostPaise;
            $value = $values[array_search($session, $sessions, true)];
            if ($value !== null) {
                $expectedTotal -= $calculator->split($coins, '0', $value)->grossPaise;
            }
        }

        $summary = app(PlatformEarningsService::class)->summary(null, null);

        $this->assertSame(['totalPaise' => $expectedTotal, 'hostPaise' => $expectedHost, 'companyPaise' => $expectedTotal - $expectedHost], $summary);
    }

    /** @param array<string, mixed> $extra */
    private function member(string $type, array $extra = []): User
    {
        $user = User::factory()->create(['email' => null]);
        $user->forceFill(['phone_number' => '+9170'.random_int(10000000, 99999999), 'phone_verified_at' => now(), ...$extra])->save();
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => $type, 'date_of_birth' => '2000-05-10', 'city' => 'Kochi']);

        return $user->refresh();
    }
}
