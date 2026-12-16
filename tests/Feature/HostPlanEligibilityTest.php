<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Services\Auth\CustomerRegistrationService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CompletesWithdrawals;
use Tests\TestCase;

/** A host plan unlocks by lifetime COMPLETED withdrawals: Standard 20,000 and Premium 50,000 rupees. */
final class HostPlanEligibilityTest extends TestCase
{
    use CompletesWithdrawals;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HostCallPlanSeeder::class);
    }

    public function test_seeded_thresholds(): void
    {
        $this->assertSame(0, $this->plan('friendly')->minimum_lifetime_withdrawal_minor);
        $this->assertSame(2_000_000, $this->plan('standard')->minimum_lifetime_withdrawal_minor);
        $this->assertSame(5_000_000, $this->plan('premium')->minimum_lifetime_withdrawal_minor);
    }

    public function test_boundaries_decide_which_plans_unlock(): void
    {
        $cases = [
            [0, false, false], [1_999_999, false, false], [2_000_000, true, false],
            [4_999_999, true, false], [5_000_000, true, true],
        ];
        foreach ($cases as $i => [$paise, $standard, $premium]) {
            $girl = $this->girl("b{$i}@example.test");
            if ($paise > 0) {
                $this->withdrawal($girl, $paise);
            }
            Sanctum::actingAs($girl);
            $plans = collect($this->getJson('/api/v1/host/plans')->assertOk()->assertJsonPath('lifetime_withdrawn_minor', $paise)->json('data'))->keyBy('slug');
            $this->assertTrue($plans['friendly']['eligible']);
            $this->assertSame($standard, $plans['standard']['eligible'], "standard at {$paise}");
            $this->assertSame($premium, $plans['premium']['eligible'], "premium at {$paise}");
            $this->assertSame(2_000_000, $plans['standard']['minimum_lifetime_withdrawal_minor']);
            $this->getJson('/api/v1/host/plans/current')->assertOk()->assertJsonPath('data.lifetime_withdrawn_minor', $paise);
        }
    }

    public function test_only_completed_withdrawals_count_and_they_add_up(): void
    {
        $girl = $this->girl();
        foreach (['pending', 'approved', 'rejected', 'failed'] as $status) {
            $this->withdrawal($girl, 9_000_000, $status);
        }
        $other = $this->girl('other@example.test');
        $this->withdrawal($other, 9_000_000);
        Sanctum::actingAs($girl);
        $this->getJson('/api/v1/host/plans')->assertOk()->assertJsonPath('lifetime_withdrawn_minor', 0);

        $this->withdrawal($girl, 1_000_000);
        $this->withdrawal($girl, 1_000_000);
        $this->getJson('/api/v1/host/plans')->assertJsonPath('lifetime_withdrawn_minor', 2_000_000);
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('standard')->id])->assertOk()->assertJsonPath('data.plan.slug', 'standard');
    }

    public function test_selecting_an_ineligible_plan_is_refused_and_changes_nothing(): void
    {
        $girl = $this->girl();
        $this->withdrawal($girl, 1_999_999);
        $this->withdrawal($girl, 9_000_000, 'pending');
        Sanctum::actingAs($girl);

        $response = $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('standard')->id])
            ->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $this->assertStringContainsString('₹20,000', $response->json('errors.plan_id.0'));
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('premium')->id])->assertUnprocessable();

        $fresh = $girl->fresh();
        $this->assertSame($this->plan('friendly')->id, $fresh->host_call_plan_id);
        $this->assertNull($fresh->host_plan_selected_at);
        $this->assertSame(1, DB::table('host_call_plan_selections')->where('host_user_id', $girl->id)->count());
    }

    public function test_the_mobile_api_path_refuses_an_ineligible_plan_too_and_lists_eligibility(): void
    {
        $girl = $this->girl();
        $this->withdrawal($girl, 2_000_000);
        Sanctum::actingAs($girl);

        $this->putJson('/api/mobile/v1/host/plans/selection', ['plan_id' => $this->plan('premium')->id])
            ->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $this->assertSame($this->plan('friendly')->id, $girl->fresh()->host_call_plan_id);

        $this->putJson('/api/mobile/v1/host/plans/selection', ['plan_id' => $this->plan('standard')->id])->assertOk();
    }

    public function test_eligibility_is_live_after_a_withdrawal_completes(): void
    {
        $girl = $this->girl();
        $this->withdrawal($girl, 2_000_000, 'approved');
        Sanctum::actingAs($girl);
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('standard')->id])->assertUnprocessable();

        DB::table('withdrawal_requests')->where('user_id', $girl->id)->update(['status' => 'completed']);
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('standard')->id])->assertOk();
    }

    public function test_admin_assignment_of_an_ineligible_plan_is_refused(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $girl = $this->girl();
        $this->withdrawal($girl, 1_999_999);
        $this->loginAdmin();

        $this->patch("/admin/users/{$girl->id}/host-plan", ['plan_id' => $this->plan('standard')->id, 'reason' => 'Requested'])
            ->assertSessionHasErrors('plan_id');
        $this->assertSame($this->plan('friendly')->id, $girl->fresh()->host_call_plan_id);

        $this->withdrawal($girl, 1);
        $this->patch("/admin/users/{$girl->id}/host-plan", ['plan_id' => $this->plan('standard')->id, 'reason' => 'Requested'])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->plan('standard')->id, $girl->fresh()->host_call_plan_id);
    }

    public function test_admin_plan_form_saves_and_validates_the_minimum(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $this->loginAdmin();
        $plan = $this->plan('standard');
        $payload = fn (mixed $minimum): array => [
            'name' => $plan->name, 'slug' => $plan->slug, 'description' => 'x', 'chat_message_limit' => 20, 'chat_coins_per_package' => 15,
            'audio_coins_per_minute' => 30, 'video_coins_per_minute' => 60, 'commission_percentage' => '30.00', 'is_active' => true,
            'is_default' => false, 'sort_order' => 2, 'reason' => 'Tune', 'minimum_lifetime_withdrawal_minor' => $minimum,
        ];

        $this->patch("/admin/host-plans/{$plan->id}", $payload(-1))->assertSessionHasErrors('minimum_lifetime_withdrawal_minor');
        $this->patch("/admin/host-plans/{$plan->id}", $payload('abc'))->assertSessionHasErrors('minimum_lifetime_withdrawal_minor');
        $this->assertSame(2_000_000, $plan->fresh()->minimum_lifetime_withdrawal_minor);
        $this->patch("/admin/host-plans/{$plan->id}", $payload(3_000_000))->assertSessionHasNoErrors();
        $this->assertSame(3_000_000, $plan->fresh()->minimum_lifetime_withdrawal_minor);
    }

    public function test_the_default_plan_can_never_need_withdrawals(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $this->loginAdmin();
        $friendly = $this->plan('friendly');
        $standard = $this->plan('standard');
        $payload = fn (HostCallPlan $plan, array $over): array => [
            'name' => $plan->name, 'slug' => $plan->slug, 'description' => 'x', 'chat_message_limit' => 20, 'chat_coins_per_package' => 15,
            'audio_coins_per_minute' => 30, 'video_coins_per_minute' => 60, 'commission_percentage' => '30.00', 'is_active' => true,
            'is_default' => $plan->is_default, 'sort_order' => $plan->sort_order, 'reason' => 'Tune',
            'minimum_lifetime_withdrawal_minor' => $plan->minimum_lifetime_withdrawal_minor, ...$over,
        ];

        // A plan that needs withdrawals cannot become the default.
        $this->patch("/admin/host-plans/{$standard->id}", $payload($standard, ['is_default' => true]))->assertSessionHasErrors('minimum_lifetime_withdrawal_minor');
        // The current default cannot get a minimum above 0.
        $this->patch("/admin/host-plans/{$friendly->id}", $payload($friendly, ['minimum_lifetime_withdrawal_minor' => 100]))->assertSessionHasErrors('minimum_lifetime_withdrawal_minor');
        $this->assertTrue($friendly->fresh()->is_default);
        $this->assertSame(0, $friendly->fresh()->minimum_lifetime_withdrawal_minor);
        $this->assertFalse($standard->fresh()->is_default);

        // With the minimum at 0 it can be the default.
        $this->patch("/admin/host-plans/{$standard->id}", $payload($standard, ['is_default' => true, 'minimum_lifetime_withdrawal_minor' => 0]))->assertSessionHasNoErrors();
        $this->assertTrue($standard->fresh()->is_default);
    }

    public function test_command_moves_hosts_down_defaults_null_plans_and_is_idempotent(): void
    {
        $premium = $this->plan('premium');
        $standard = $this->plan('standard');
        $friendly = $this->plan('friendly');

        $overPremium = $this->girl('a@example.test', $premium);
        $overPremium->forceFill(['host_plan_selected_at' => now()->subDay()])->save();
        $this->withdrawal($overPremium, 2_500_000);
        $this->withdrawal($overPremium, 9_000_000, 'pending');
        $stillOk = $this->girl('b@example.test', $premium);
        $this->withdrawal($stillOk, 5_000_000);
        $onStandardNone = $this->girl('c@example.test', $standard);
        $noPlan = $this->girl('d@example.test');
        $noPlan->forceFill(['host_call_plan_id' => null])->save();
        $boy = User::factory()->create(['status' => 'active']);
        $boy->profile()->create(['account_type' => 'boy', 'city' => 'Kochi']);
        $historyBefore = DB::table('host_call_plan_selections')->orderBy('id')->get()->toArray();

        $this->artisan('host-plans:enforce-eligibility')
            ->expectsOutputToContain('4 girls: 2 moved down, 1 given the default plan, 1 unchanged')->assertSuccessful();

        $this->assertSame($standard->id, $overPremium->fresh()->host_call_plan_id);
        $this->assertNull($overPremium->fresh()->host_plan_selected_at);
        $this->assertSame($premium->id, $stillOk->fresh()->host_call_plan_id);
        $this->assertSame($friendly->id, $onStandardNone->fresh()->host_call_plan_id);
        $this->assertSame($friendly->id, $noPlan->fresh()->host_call_plan_id);
        $this->assertNull($boy->fresh()->host_call_plan_id);

        $row = DB::table('host_call_plan_selections')->where('host_user_id', $overPremium->id)->orderByDesc('id')->first();
        $this->assertSame('standard', $row->plan_slug);
        $this->assertSame('system', $row->source);
        $this->assertSame(3, DB::table('host_call_plan_selections')->where('source', 'system')->count());
        foreach ($historyBefore as $old) {
            $this->assertEquals($old, DB::table('host_call_plan_selections')->where('id', $old->id)->first());
        }

        // No wait timer: she can switch up the moment she qualifies.
        $this->withdrawal($overPremium, 2_500_000);
        Sanctum::actingAs($overPremium->fresh());
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $premium->id])->assertOk()->assertJsonPath('data.plan.slug', 'premium');

        // Second run: nothing left to do (she is eligible again, the rest were fixed).
        $count = DB::table('host_call_plan_selections')->count();
        $this->artisan('host-plans:enforce-eligibility')->expectsOutputToContain('0 moved down, 0 given the default plan, 4 unchanged')->assertSuccessful();
        $this->assertSame($count, DB::table('host_call_plan_selections')->count());
    }

    public function test_the_enforcer_only_picks_plans_she_qualifies_for_and_leaves_her_when_none_fits(): void
    {
        $premium = $this->plan('premium');
        $girl = $this->girl('n@example.test', $premium);
        // No active plan has a minimum of 0, so nothing fits her (0 withdrawn).
        HostCallPlan::query()->where('slug', 'friendly')->update(['is_active' => false]);
        $before = DB::table('host_call_plan_selections')->count();

        $this->artisan('host-plans:enforce-eligibility')->expectsOutputToContain('1 girls could not be moved')->assertSuccessful();

        $this->assertSame($premium->id, $girl->fresh()->host_call_plan_id);
        $this->assertSame($before, DB::table('host_call_plan_selections')->count());
    }

    public function test_only_paid_hosts_without_a_plan_get_the_default(): void
    {
        $paid = $this->girl('p@example.test');
        $paid->forceFill(['host_call_plan_id' => null])->save();
        $cleared = $this->girl('c@example.test');
        $cleared->forceFill(['host_call_plan_id' => null, 'is_paid_host' => false])->save();

        $this->artisan('host-plans:enforce-eligibility')->expectsOutputToContain('1 given the default plan')->assertSuccessful();

        $this->assertSame($this->plan('friendly')->id, $paid->fresh()->host_call_plan_id);
        $this->assertNull($cleared->fresh()->host_call_plan_id);
    }

    public function test_raising_a_plans_minimum_moves_its_hosts_down_after_saving(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $this->loginAdmin();
        $standard = $this->plan('standard');
        $onStandard = $this->girl('s@example.test', $standard);
        $this->withdrawal($onStandard, 2_000_000);
        $rich = $this->girl('r@example.test', $standard);
        $this->withdrawal($rich, 3_000_000);
        $other = $this->girl('o@example.test', $this->plan('premium'));

        $this->patch("/admin/host-plans/{$standard->id}", [
            'name' => $standard->name, 'slug' => $standard->slug, 'description' => 'x', 'chat_message_limit' => 20, 'chat_coins_per_package' => 15,
            'audio_coins_per_minute' => 30, 'video_coins_per_minute' => 60, 'commission_percentage' => '30.00', 'is_active' => true,
            'is_default' => false, 'sort_order' => 2, 'reason' => 'Raise', 'minimum_lifetime_withdrawal_minor' => 2_500_000,
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->plan('friendly')->id, $onStandard->fresh()->host_call_plan_id);
        $this->assertSame($standard->id, $rich->fresh()->host_call_plan_id);
        // Scoped to the edited plan: a girl on another plan is not touched by this save.
        $this->assertSame($this->plan('premium')->id, $other->fresh()->host_call_plan_id);
        $this->assertSame('system', DB::table('host_call_plan_selections')->where('host_user_id', $onStandard->id)->orderByDesc('id')->value('source'));
    }

    public function test_the_threshold_migration_never_gives_the_default_plan_a_minimum(): void
    {
        $migration = require database_path('migrations/2026_12_16_000001_add_withdrawal_threshold_to_host_call_plans.php');
        $migration->down();
        HostCallPlan::query()->where('slug', 'standard')->update(['is_default' => true]);
        HostCallPlan::query()->where('slug', 'friendly')->update(['is_default' => false]);

        ob_start();
        $migration->up();
        $output = ob_get_clean();

        $this->assertStringContainsString('Skipped the withdrawal minimum for the default plan "Standard"', $output);
        $this->assertSame(0, $this->plan('standard')->minimum_lifetime_withdrawal_minor);
        $this->assertSame(5_000_000, $this->plan('premium')->minimum_lifetime_withdrawal_minor);
    }

    public function test_registration_gives_a_new_girl_the_default_plan_without_a_wait(): void
    {
        $girl = app(CustomerRegistrationService::class)->register([
            'name' => 'New Host', 'email' => 'new-host@example.test', 'password' => 'a-long-test-password',
            'account_type' => 'girl', 'date_of_birth' => '1999-01-01', 'city' => 'Kochi',
        ]);

        $this->assertSame($this->plan('friendly')->id, $girl->fresh()->host_call_plan_id);
        $this->assertTrue($girl->fresh()->is_paid_host);
        $this->assertNull($girl->fresh()->host_plan_selected_at);
    }

    private function plan(string $slug): HostCallPlan
    {
        return HostCallPlan::query()->where('slug', $slug)->firstOrFail();
    }

    private function girl(string $email = 'girl@example.test', ?HostCallPlan $plan = null): User
    {
        $plan ??= $this->plan('friendly');
        $user = User::factory()->acceptedHostTermsIf(true)->create(['email' => $email]);
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'is_paid_host' => true, 'host_call_plan_id' => $plan->id])->save();
        $user->profile()->create(['account_type' => 'girl', 'city' => 'Kochi']);
        DB::table('host_call_plan_selections')->insert([
            'host_user_id' => $user->id, 'host_call_plan_id' => $plan->id, 'plan_name' => $plan->name, 'plan_slug' => $plan->slug,
            'chat_message_limit' => $plan->chat_message_limit, 'chat_coins_per_package' => $plan->chat_coins_per_package,
            'audio_coins_per_minute' => $plan->audio_coins_per_minute, 'video_coins_per_minute' => $plan->video_coins_per_minute,
            'commission_percentage' => $plan->commission_percentage, 'selected_at' => now()->subDays(40),
        ]);

        return $user->refresh();
    }

    private function loginAdmin(): void
    {
        $admin = AdminUser::query()->create(['name' => 'Admin', 'email' => 'eligibility@example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple'])->assertRedirect();
    }
}
