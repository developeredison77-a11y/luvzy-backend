<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\HostCallPlanSelection;
use App\Models\User;
use App\Services\HostCallPlanSelectionService;
use App\Services\HostCallPricingService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class HostCallPlanManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_default_plans_seed_idempotently_and_preserve_admin_prices(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $this->assertSame(10, $friendly->chat_coins_per_package);
        $this->assertSame(20, $friendly->audio_coins_per_minute);
        $this->assertSame(40, $friendly->video_coins_per_minute);
        $this->assertSame('30.00', $friendly->commission_percentage);
        $this->assertTrue($friendly->is_default);

        $friendly->update(['chat_coins_per_package' => 17]);
        $this->seed(HostCallPlanSeeder::class);

        $this->assertDatabaseCount('host_call_plans', 3);
        $this->assertSame(17, $friendly->fresh()->chat_coins_per_package);
        $this->assertSame(1, HostCallPlan::query()->where('is_active', true)->where('is_default', true)->count());
    }

    public function test_seeder_does_not_create_a_second_default_after_administrator_renames_friendly(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        HostCallPlan::query()->where('slug', 'friendly')->update(['slug' => 'welcoming']);

        $this->seed(HostCallPlanSeeder::class);
        $this->seed(HostCallPlanSeeder::class);

        $this->assertDatabaseCount('host_call_plans', 4);
        $this->assertSame(1, HostCallPlan::query()->where('is_active', true)->where('is_default', true)->count());
        $this->assertFalse(HostCallPlan::query()->where('slug', 'friendly')->firstOrFail()->is_default);
        $this->assertTrue(HostCallPlan::query()->where('slug', 'welcoming')->firstOrFail()->is_default);
    }

    public function test_legacy_user_rate_columns_are_removed_by_the_guarded_migration(): void
    {
        $this->assertFalse(Schema::hasColumn('users', 'coins_per_minute'));
        $this->assertFalse(Schema::hasColumn('users', 'coins_per_minute_video'));
        $this->assertFalse(Schema::hasColumn('users', 'coins_per_minute_audio'));
        $this->assertFalse(Schema::hasColumn('users', 'coins_per_minute_chat'));
    }

    public function test_finance_admin_manages_plans_and_default_is_exclusive(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $this->loginAs('finance-manager');
        $standard = HostCallPlan::query()->where('slug', 'standard')->firstOrFail();

        $this->patch('/admin/host-plans/'.$standard->id, [
            'name' => 'Standard Plus', 'slug' => 'standard-plus', 'description' => 'Updated plan for regular engagement.',
            'chat_message_limit' => 20, 'chat_coins_per_package' => 16, 'audio_coins_per_minute' => 31,
            'video_coins_per_minute' => 62, 'commission_percentage' => '30.00', 'is_active' => true,
            'is_default' => true, 'minimum_lifetime_withdrawal_minor' => 0, 'sort_order' => 2, 'reason' => 'Approved updated interaction prices for hosts.',
        ])->assertRedirect();

        $this->assertSame(1, HostCallPlan::query()->where('is_active', true)->where('is_default', true)->count());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'host_plans.updated', 'after_values->chat_coins_per_package' => 16]);

        $this->loginAs('customer-support');
        $this->get('/admin/host-plans')->assertForbidden();
    }

    public function test_finance_admin_can_create_plan_without_changing_the_current_default(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $this->loginAs('finance-manager');

        $this->post('/admin/host-plans', [
            'name' => 'Starter Plus',
            'slug' => 'starter-plus',
            'description' => 'A new approved plan for future host selections.',
            'chat_message_limit' => 20,
            'chat_coins_per_package' => 12,
            'audio_coins_per_minute' => 24,
            'video_coins_per_minute' => 48,
            'commission_percentage' => '30.00',
            'is_active' => true,
            'is_default' => false,
            'sort_order' => 4,
            'reason' => 'Approved a new host interaction plan.',
        ])->assertRedirect();

        $this->assertDatabaseHas('host_call_plans', [
            'slug' => 'starter-plus',
            'is_active' => true,
            'is_default' => false,
        ]);
        $this->assertSame(1, HostCallPlan::query()->where('is_active', true)->where('is_default', true)->count());
    }

    public function test_finance_admin_can_configure_chat_warning_and_view_message_metrics(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $this->loginAs('finance-manager');

        $this->patch('/admin/host-plans/settings', [
            'minimum_change_interval_days' => 7,
            'chat_low_message_warning_threshold' => 2,
            'reason' => 'Set a closer warning for the chat allowance.',
        ])->assertRedirect();

        $this->assertDatabaseHas('host_call_plan_settings', ['id' => 1, 'chat_low_message_warning_threshold' => 2]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'host_plans.settings_updated']);
        $this->get('/admin/host-plans')->assertInertia(fn ($page) => $page
            ->component('Admin/HostPlans/Index')
            ->where('settings.chat_low_message_warning_threshold', 2)
            ->where('messagingSummary.messagesSent', 0)
            ->where('messagingSummary.allowanceConsumed', 0)
            ->where('messagingSummary.extensionPurchases', 0)
            ->where('messagingSummary.extensionCoins', 0));

        $this->loginAs('customer-support');
        $this->patch('/admin/host-plans/settings', [
            'minimum_change_interval_days' => 7,
            'chat_low_message_warning_threshold' => 3,
            'reason' => 'Attempt to edit chat warning settings.',
        ])->assertForbidden();
    }

    public function test_soft_deleted_plan_slug_cannot_be_reused(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $this->loginAs('finance-manager');
        $retired = HostCallPlan::query()->create([
            'name' => 'Retired Plan',
            'slug' => 'retired-plan',
            'chat_message_limit' => 20,
            'chat_coins_per_package' => 11,
            'audio_coins_per_minute' => 22,
            'video_coins_per_minute' => 44,
            'commission_percentage' => '30.00',
            'is_active' => false,
            'is_default' => false,
            'sort_order' => 4,
        ]);
        $retired->delete();

        $this->post('/admin/host-plans', [
            'name' => 'Replacement Plan',
            'slug' => 'retired-plan',
            'description' => 'Replacement plan with an already reserved slug.',
            'chat_message_limit' => 20,
            'chat_coins_per_package' => 12,
            'audio_coins_per_minute' => 24,
            'video_coins_per_minute' => 48,
            'commission_percentage' => '30.00',
            'is_active' => true,
            'is_default' => false,
            'sort_order' => 5,
            'reason' => 'Attempted to reuse a reserved retired plan slug.',
        ])->assertSessionHasErrors('slug');

        $this->assertDatabaseCount('host_call_plans', 4);
    }

    public function test_host_can_select_only_active_admin_prices_and_history_keeps_snapshot(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $host = $this->createHost();
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $standard = HostCallPlan::query()->where('slug', 'standard')->firstOrFail();
        $this->assertTrue($host->fresh()->is_paid_host);
        $this->assertSame('girl', $host->fresh()->profile?->account_type);
        $this->assertSame('active', $host->fresh()->status);

        $this->actingAs($host)->putJson('/api/v1/host/plans/selection', [
            'plan_id' => $friendly->id,
            'video_coins_per_minute' => 1,
            'commission_percentage' => 0,
        ])->assertOk()->assertJsonPath('data.plan.video_coins_per_minute', 40);
        $friendly->update(['video_coins_per_minute' => 99]);
        $this->assertSame(40, HostCallPlanSelection::query()->firstOrFail()->video_coins_per_minute);

        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $standard->id])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $standard->update(['is_active' => false]);
        $this->travel(8)->days();
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $standard->id])->assertUnprocessable();
        $this->assertSame($friendly->id, $host->fresh()->host_call_plan_id);
    }

    public function test_only_designated_female_hosts_can_access_host_plan_endpoints(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy']);

        $this->actingAs($user)->getJson('/api/v1/host/plans')->assertForbidden();
    }

    public function test_discovery_marks_paid_hosts_and_returns_plan_snapshot_without_legacy_chat_rate_or_private_commission(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $host = $this->createHost();
        $host->profile->forceFill(['date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City'])->save();
        $host->forceFill([
            'is_verified' => true,
            'presence_status' => 'online', 'last_seen_at' => now(),
            'profile_image_path' => 'user-profile-images/'.$host->id.'/sample.png',
        ])->save();
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        app(HostCallPlanSelectionService::class)->select($host, $plan->id);

        $viewer = User::factory()->create();
        $viewer->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString()]);
        $viewer->refresh();

        $this->actingAs($viewer)->getJson('/api/v1/home/active-girls')->assertOk()
            ->assertJsonPath('data.0.is_paid_host', true)
            ->assertJsonPath('data.0.coins_per_minute_video', 40)
            ->assertJsonPath('data.0.chat_coins_per_package', 10)
            ->assertJsonPath('data.0.chat_message_limit', 20)
            ->assertJsonPath('data.0.host_call_plan.id', $plan->id)
            ->assertJsonMissingPath('data.0.coins_per_minute_chat')
            ->assertJsonMissingPath('data.0.host_call_plan.commission_percentage');

        $this->getJson('/api/v1/home/random-call-profiles?mode=audio')->assertOk()
            ->assertJsonPath('mode', 'audio')
            ->assertJsonPath('minimum_coins_per_minute', 20)
            ->assertJsonPath('data.0.coins_per_minute_audio', 20)
            ->assertJsonPath('data.0.coins_per_minute_video', 40)
            ->assertJsonMissingPath('data.0.host_call_plan.commission_percentage');
    }

    public function test_host_pricing_service_uses_only_assigned_plan_and_blocks_pending_hosts(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $host = $this->createHost();
        $pricing = app(HostCallPricingService::class);

        try {
            $pricing->getVideoRate($host);
            $this->fail('A paid host without an assigned plan must not receive a price.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }

        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $host->forceFill(['host_call_plan_id' => $friendly->id])->save();
        $this->assertSame(40, $pricing->getVideoRate($host->fresh()));
        $this->assertSame(20, $pricing->getAudioRate($host->fresh()));
        $this->assertSame(['message_limit' => 20, 'coins_per_package' => 10], $pricing->getChatPackage($host->fresh()));
    }

    private function createHost(): User
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true])->save();
        $host->profile()->create(['account_type' => 'girl']);

        return $host;
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Host Plan Admin',
            'email' => $roleSlug.'@host-plans.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
