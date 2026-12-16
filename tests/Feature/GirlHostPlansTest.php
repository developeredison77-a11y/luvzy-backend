<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostCallPlan;
use App\Models\User;
use App\Services\Auth\CustomerRegistrationService;
use Database\Factories\UserFactory;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CompletesWithdrawals;
use Tests\TestCase;

/** Every girl is an earning host: default plan at sign-up, her own choice of plan, earnings shown per plan. */
final class GirlHostPlansTest extends TestCase
{
    use CompletesWithdrawals;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HostCallPlanSeeder::class);
    }

    public function test_a_new_girl_gets_the_default_plan_sees_her_earnings_and_can_choose_another_plan_at_once(): void
    {
        $girl = $this->registerGirl();
        $this->assertTrue($girl->is_paid_host);
        $this->assertSame(HostCallPlan::query()->where('is_default', true)->value('id'), $girl->host_call_plan_id);
        Sanctum::actingAs($girl);

        $plans = collect($this->getJson('/api/v1/host/plans')->assertOk()->json('data'))->keyBy('slug');
        $this->assertSame(['friendly', 'standard', 'premium'], $plans->keys()->all());
        // Friendly: 10-coin pack, 20 coins/min audio, 40 coins/min video at INR 0.20 x 30%.
        $this->assertSame(['chat_package' => 60, 'audio_minute' => 120, 'video_minute' => 240], $plans['friendly']['earnings_paise']);
        $this->assertTrue($plans['friendly']['is_default']);
        $this->assertSame('30.00', $plans['friendly']['commission_percentage']);

        $this->getJson('/api/v1/host/plans/current')->assertOk()
            ->assertJsonPath('data.plan.slug', 'friendly')->assertJsonPath('data.selected_at', null)
            ->assertJsonPath('data.next_change_at', null)->assertJsonPath('data.change_interval_days', 7);

        $premium = (int) $plans['premium']['id'];
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $premium])->assertOk()
            ->assertJsonPath('data.plan.slug', 'premium')
            ->assertJsonPath('data.next_change_at', fn ($value): bool => is_string($value));
        $this->assertSame($premium, $girl->fresh()->host_call_plan_id);

        // Her own change starts the 7-day wait.
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => (int) $plans['standard']['id']])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $this->travel(8)->days();
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => (int) $plans['standard']['id']])->assertOk()->assertJsonPath('data.plan.slug', 'standard');
    }

    public function test_boys_have_no_host_plans(): void
    {
        $boy = User::factory()->create();
        $boy->forceFill(['status' => 'active'])->save();
        $boy->profile()->create(['account_type' => 'boy', 'city' => 'Kochi']);
        Sanctum::actingAs($boy);

        $this->getJson('/api/v1/host/plans')->assertForbidden();
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => 1])->assertForbidden();
    }

    public function test_the_migration_makes_existing_girls_earning_hosts_and_frees_an_automatic_plan(): void
    {
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $noPlan = $this->member('girl');
        $autoPlan = $this->member('girl', ['host_call_plan_id' => $friendly->id, 'host_plan_selected_at' => now()]);
        $this->selection($autoPlan, $friendly);
        $chosen = $this->member('girl', ['host_call_plan_id' => $friendly->id, 'host_plan_selected_at' => now()]);
        $this->selection($chosen, $friendly);
        $this->selection($chosen, $friendly);
        $boy = $this->member('boy');

        (require database_path('migrations/2026_11_21_000005_make_every_girl_an_earning_host.php'))->up();

        foreach ([$noPlan, $autoPlan, $chosen] as $girl) {
            $this->assertTrue((bool) $girl->fresh()->is_paid_host);
            $this->assertNotNull($girl->fresh()->host_call_plan_id);
        }
        $this->assertNull($autoPlan->fresh()->host_plan_selected_at);
        $this->assertNotNull($chosen->fresh()->host_plan_selected_at);
        $this->assertFalse((bool) $boy->fresh()->is_paid_host);
        $this->assertSame(1, DB::table('host_call_plan_selections')->where('host_user_id', $noPlan->id)->count());
    }

    public function test_a_girl_whose_plan_was_deactivated_can_switch_at_once(): void
    {
        $girl = $this->registerGirl();
        Sanctum::actingAs($girl);
        $standard = (int) HostCallPlan::query()->where('slug', 'standard')->value('id');
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $standard])->assertOk()
            ->assertJsonPath('data.next_change_at', fn ($value): bool => is_string($value));
        HostCallPlan::query()->whereKey($standard)->update(['is_active' => false]);
        // The page must not show a wait (and block her) when the server would let her switch.
        $this->getJson('/api/v1/host/plans/current')->assertOk()->assertJsonPath('data.next_change_at', null);

        // Inside her 7-day wait, but she cannot be called on a deactivated plan, so she may move now.
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => (int) HostCallPlan::query()->where('slug', 'premium')->value('id')])
            ->assertOk()->assertJsonPath('data.plan.slug', 'premium');
    }

    public function test_the_migration_respects_an_admin_switch_off_later_admin_plans_and_deleted_plans(): void
    {
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        // A deleted plan that would otherwise sort first must never be handed out.
        $deleted = HostCallPlan::query()->where('slug', 'premium')->firstOrFail();
        $deleted->forceFill(['sort_order' => 0, 'is_default' => true])->save();
        $friendly->forceFill(['is_default' => false])->save();
        $deleted->delete();

        $switchedOff = $this->member('girl', ['host_call_plan_id' => $friendly->id]);
        DB::table('admin_audit_logs')->insert([
            'action' => 'users.updated', 'subject_type' => User::class, 'subject_id' => (string) $switchedOff->id,
            'before_values' => json_encode(['is_paid_host' => true]), 'after_values' => json_encode(['is_paid_host' => false]),
            'result' => 'succeeded', 'created_at' => now(),
        ]);
        $adminAssigned = $this->member('girl', ['host_call_plan_id' => $friendly->id, 'host_plan_selected_at' => now()->addDays(3)]);
        $this->selection($adminAssigned, $friendly);
        $noPlan = $this->member('girl');

        (require database_path('migrations/2026_11_21_000005_make_every_girl_an_earning_host.php'))->up();

        $this->assertFalse((bool) $switchedOff->fresh()->is_paid_host);
        $this->assertNotNull($adminAssigned->fresh()->host_plan_selected_at);
        $this->assertNotSame($deleted->id, $noPlan->fresh()->host_call_plan_id);
        $this->assertNotNull($noPlan->fresh()->host_call_plan_id);
    }

    private function registerGirl(): User
    {
        $girl = app(CustomerRegistrationService::class)->register([
            'name' => 'New Host', 'email' => 'new-host@example.test', 'password' => 'a-long-test-password',
            'account_type' => 'girl', 'date_of_birth' => '1999-01-01', 'city' => 'Kochi',
        ]);
        // A new girl waits for admin verification and must accept the Host Terms; these tests are about her host plans.
        $girl->forceFill(['is_verified' => true])->save();
        UserFactory::recordHostTermsAcceptance($girl);
        // These tests are about choosing between plans: she has already withdrawn enough to unlock all of them.
        $this->withdrawal($girl, 5_000_000);

        return $girl->fresh();
    }

    /** @param array<string, mixed> $extra */
    private function member(string $type, array $extra = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true, ...$extra])->save();
        $user->profile()->create(['account_type' => $type, 'city' => 'Kochi']);

        return $user;
    }

    private function selection(User $girl, HostCallPlan $plan): void
    {
        DB::table('host_call_plan_selections')->insert([
            'host_user_id' => $girl->id, 'host_call_plan_id' => $plan->id, 'plan_name' => $plan->name, 'plan_slug' => $plan->slug,
            'chat_message_limit' => $plan->chat_message_limit, 'chat_coins_per_package' => $plan->chat_coins_per_package,
            'audio_coins_per_minute' => $plan->audio_coins_per_minute, 'video_coins_per_minute' => $plan->video_coins_per_minute,
            'commission_percentage' => $plan->commission_percentage, 'selected_at' => now(),
        ]);
    }
}
