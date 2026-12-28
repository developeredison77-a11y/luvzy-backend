<?php

namespace Tests\Feature\Admin;

use App\Events\MemberPageUpdated;
use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\UserProfile;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CompletesWithdrawals;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use CompletesWithdrawals;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_user_list_search_and_filters_are_server_side_and_profile_data_is_minimized(): void
    {
        $admin = $this->loginAs('operations-admin');
        $target = User::factory()->create(['name' => 'Mira Test', 'email' => 'mira@example.test']);
        UserProfile::query()->create(['user_id' => $target->id, 'account_type' => 'girl', 'city' => 'Pune', 'date_of_birth' => null]);
        User::factory()->create(['name' => 'Other Person', 'email' => 'other@example.test']);

        $this->get('/admin/hosts?search=Mira&sort=name&direction=asc&per_page=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Users/Index')
                ->where('users.total', 1)
                ->where('users.data.0.id', $target->id)
                ->where('users.data.0.accountType', 'girl')
                ->where('users.data.0.profileImageUrl', null)
                ->where('users.data.0.presenceStatus', 'unknown')
                ->where('can.managePresence', true)
                ->where('analytics.summary.matchingUsers', 1)
                ->where('analytics.profileCoverage.population', 1)
                ->where('analytics.profileCoverage.profile_record', 1)
                ->where('analytics.profileCoverage.account_type', 1)
                ->where('analytics.profileCoverage.city', 1)
                ->where('analytics.profileCoverage.date_of_birth', 0)
                ->where('analytics.accountTypes.0.segment', 'girl')
                ->where('analytics.accountTypes.0.count', 1)
                ->missing('users.data.0.email'));

        $this->get('/admin/users/'.$target->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Users/Show')
                ->where('user.profile.city', 'Pune')
                ->where('user.contact', null));
    }

    public function test_support_role_cannot_view_restricted_profile_fields(): void
    {
        $this->loginAs('customer-support');
        $user = User::factory()->create();
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'boy', 'city' => 'Kochi']);

        $this->get('/admin/users/'.$user->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('user.profile', null));
    }

    public function test_admin_assigns_approved_host_plan_and_legacy_prices_are_ignored(): void
    {
        $this->loginAs('operations-admin');
        $this->seed(HostCallPlanSeeder::class);
        $user = User::factory()->create();
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'girl', 'city' => 'Kochi']);
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();

        $this->get('/admin/users/'.$user->id.'/edit')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Users/Edit')
            ->where('user.defaultHostCallPlanId', $friendly->id)
            ->where('user.isPaidHost', false)
            ->where('user.hostCallPlans.0.name', 'Friendly')
            ->missing('user.coinsPerMinuteVideo'));

        $this->patch('/admin/users/'.$user->id, [
            'name' => $user->name,
            'host_call_plan_id' => $friendly->id,
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'is_paid_host' => true,
            'account_type' => 'girl',
            'coins_per_minute_video' => 1,
            'coins_per_minute_audio' => 1,
            'coins_per_minute_chat' => 1,
            'reason' => 'Approved the Friendly host plan assignment.',
        ])->assertRedirect(route('admin.users.show', $user));

        $this->assertSame($friendly->id, $user->fresh()->host_call_plan_id);
        $this->assertTrue($user->fresh()->is_paid_host);
        $this->assertDatabaseHas('host_call_plan_selections', [
            'host_user_id' => $user->id,
            'host_call_plan_id' => $friendly->id,
            'video_coins_per_minute' => 40,
        ]);
        $this->assertArrayNotHasKey('coins_per_minute_video', $user->fresh()->getAttributes());
    }

    public function test_admin_can_preassign_plan_to_a_girl_without_enabling_paid_host_pricing(): void
    {
        $this->loginAs('operations-admin');
        $this->seed(HostCallPlanSeeder::class);
        $user = User::factory()->create();
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'girl', 'city' => 'Kochi']);
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();

        $this->patch('/admin/users/'.$user->id, [
            'name' => $user->name,
            'host_call_plan_id' => $friendly->id,
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'is_paid_host' => false,
            'account_type' => 'girl',
            'reason' => 'Preassigned Friendly without enabling paid host pricing.',
        ])->assertRedirect(route('admin.users.show', $user));

        $this->assertSame($friendly->id, $user->fresh()->host_call_plan_id);
        $this->assertFalse($user->fresh()->is_paid_host);
        $this->assertDatabaseHas('host_call_plan_selections', [
            'host_user_id' => $user->id,
            'host_call_plan_id' => $friendly->id,
        ]);
    }

    public function test_enabling_paid_host_without_explicit_plan_uses_the_current_active_default(): void
    {
        $this->loginAs('operations-admin');
        $this->seed(HostCallPlanSeeder::class);
        HostCallPlan::query()->where('slug', 'friendly')->update(['is_default' => false]);
        $standard = HostCallPlan::query()->where('slug', 'standard')->firstOrFail();
        // The default plan must be open to new hosts (no withdrawals needed).
        $standard->update(['is_default' => true, 'minimum_lifetime_withdrawal_minor' => 0]);
        $user = User::factory()->create();
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'girl', 'city' => 'Kochi']);

        $this->patch('/admin/users/'.$user->id, [
            'name' => $user->name,
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'is_paid_host' => true,
            'account_type' => 'girl',
            'reason' => 'Enabled approved paid host with current default plan.',
        ])->assertRedirect(route('admin.users.show', $user));

        $this->assertSame($standard->id, $user->fresh()->host_call_plan_id);
        $this->assertTrue($user->fresh()->is_paid_host);
        $this->assertDatabaseHas('host_call_plan_selections', [
            'host_user_id' => $user->id,
            'host_call_plan_id' => $standard->id,
            'video_coins_per_minute' => 60,
        ]);
    }

    public function test_admin_can_switch_an_assigned_girls_plan_and_preserves_paid_host_status(): void
    {
        $this->loginAs('operations-admin');
        $this->seed(HostCallPlanSeeder::class);
        $user = User::factory()->create(['is_paid_host' => true]);
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'girl', 'city' => 'Kochi']);
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $standard = HostCallPlan::query()->where('slug', 'standard')->firstOrFail();
        $this->withdrawal($user, 2_000_000);

        $user->forceFill([
            'host_call_plan_id' => $friendly->id,
            'host_plan_selected_at' => now()->subDays(8),
        ])->save();
        $user->hostCallPlanSelections()->create([
            'host_call_plan_id' => $friendly->id,
            'plan_name' => $friendly->name,
            'plan_slug' => $friendly->slug,
            'chat_message_limit' => $friendly->chat_message_limit,
            'chat_coins_per_package' => $friendly->chat_coins_per_package,
            'audio_coins_per_minute' => $friendly->audio_coins_per_minute,
            'video_coins_per_minute' => $friendly->video_coins_per_minute,
            'commission_percentage' => $friendly->commission_percentage,
            'selected_at' => now()->subDays(8),
        ]);

        $this->patch('/admin/users/'.$user->id, [
            'name' => $user->name,
            'host_call_plan_id' => $standard->id,
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'is_paid_host' => true,
            'account_type' => 'girl',
            'reason' => 'Moved the host to the approved Standard plan.',
        ])->assertRedirect(route('admin.users.show', $user));

        $this->assertSame($standard->id, $user->fresh()->host_call_plan_id);
        $this->assertTrue($user->fresh()->is_paid_host);
        $this->assertTrue($user->fresh()->host_plan_selected_at->isAfter(now()->subMinute()));
        $this->assertDatabaseCount('host_call_plan_selections', 2);
        $this->assertDatabaseHas('host_call_plan_selections', [
            'host_user_id' => $user->id,
            'host_call_plan_id' => $standard->id,
            'plan_name' => 'Standard',
            'chat_coins_per_package' => 15,
            'audio_coins_per_minute' => 30,
            'video_coins_per_minute' => 60,
        ]);
    }

    public function test_admin_cannot_assign_host_plan_to_a_boy_account(): void
    {
        $this->loginAs('operations-admin');
        $this->seed(HostCallPlanSeeder::class);
        $user = User::factory()->create();
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'boy', 'city' => 'Kochi']);
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();

        $this->patch('/admin/users/'.$user->id, [
            'name' => $user->name,
            'host_call_plan_id' => $friendly->id,
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'is_paid_host' => false,
            'account_type' => 'boy',
            'reason' => 'Attempted to assign a host plan to a boy account.',
        ])->assertSessionHasErrors('host_call_plan_id');

        $this->assertNull($user->fresh()->host_call_plan_id);
        $this->assertFalse($user->fresh()->is_paid_host);
    }

    public function test_admin_can_upload_replace_and_view_a_user_profile_image_with_audited_field_names_only(): void
    {
        $admin = $this->loginAs('operations-admin');
        Storage::fake('local');
        $user = User::factory()->create(['name' => 'Profile Image Test']);
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'girl', 'city' => 'Pune']);

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'coins_per_minute_video' => 100,
            'coins_per_minute_audio' => 50,
            'coins_per_minute_chat' => 10,
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'reason' => 'Support approved a profile image update.',
            'profile_image' => UploadedFile::fake()->image('first.png', 100, 100),
        ])->assertRedirect(route('admin.users.show', $user));

        $firstPath = $user->fresh()->profile_image_path;
        $this->assertIsString($firstPath);
        $this->assertSame('Pune', $user->profile()->firstOrFail()->city);
        Storage::disk('local')->assertExists($firstPath);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'users.updated',
            'subject_id' => (string) $user->id,
            'reason' => 'Support approved a profile image update.',
        ]);
        $audit = AdminAuditLog::query()->where('action', 'users.updated')->latest('id')->firstOrFail();
        $this->assertSame(['changed_fields' => ['profile_image']], $audit->after_values);
        $this->assertStringNotContainsString($firstPath, json_encode($audit->toArray(), JSON_THROW_ON_ERROR));

        $this->get(route('admin.users.profile-image', $user))
            ->assertOk()
            ->assertHeader('content-type', 'image/png')
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('x-content-type-options', 'nosniff');
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'users.profile_image_viewed',
            'subject_id' => (string) $user->id,
        ]);

        $this->get('/admin/hosts')->assertInertia(fn ($page) => $page
            ->where('can.viewProfileImages', true)
            ->where('users.data.0.profileImageUrl', route('admin.users.profile-image', $user))
            ->missing('users.data.0.profile_image_path'));

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'coins_per_minute_video' => 100,
            'coins_per_minute_audio' => 50,
            'coins_per_minute_chat' => 10,
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'reason' => 'Support rejected an invalid profile image replacement.',
            'profile_image' => UploadedFile::fake()->create('not-image.txt', 2, 'text/plain'),
        ])->assertSessionHasErrors('profile_image');
        $this->assertSame($firstPath, $user->fresh()->profile_image_path);
        Storage::disk('local')->assertExists($firstPath);

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'coins_per_minute_video' => 100,
            'coins_per_minute_audio' => 50,
            'coins_per_minute_chat' => 10,
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'reason' => 'Support approved a replacement profile image.',
            'profile_image' => UploadedFile::fake()->image('replacement.jpg', 128, 128),
        ])->assertRedirect(route('admin.users.show', $user));

        $replacementPath = $user->fresh()->profile_image_path;
        $this->assertNotSame($firstPath, $replacementPath);
        Storage::disk('local')->assertMissing($firstPath);
        Storage::disk('local')->assertExists($replacementPath);
    }

    public function test_profile_image_upload_validation_and_view_permissions_are_enforced(): void
    {
        $this->loginAs('operations-admin');
        Storage::fake('local');
        $user = User::factory()->create();

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'reason' => 'Support approved a profile image update.',
            'profile_image' => UploadedFile::fake()->create('not-image.txt', 2, 'text/plain'),
        ])->assertSessionHasErrors('profile_image');
        $this->assertNull($user->fresh()->profile_image_path);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'reason' => 'Support approved a profile image update.',
            'profile_image' => UploadedFile::fake()->image('too-large.png', 32, 32)->size(5121),
        ])->assertSessionHasErrors('profile_image');

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'reason' => 'Support approved a profile image update.',
            'profile_image' => UploadedFile::fake()->image('too-wide.png', 4097, 1),
        ])->assertSessionHasErrors('profile_image');

        $this->assertNull($user->fresh()->profile_image_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertFileExists(public_path('images/default/default-image.png'));

        $this->post('/admin/logout');
        $this->loginAs('customer-support');
        $this->get(route('admin.users.profile-image', $user))->assertForbidden();
        $this->get('/admin/users/'.$user->id.'/edit')->assertForbidden();
        $this->get('/admin/users')->assertInertia(fn ($page) => $page
            ->where('can.viewProfileImages', false)
            ->where('users.data.0.profileImageUrl', null)
            ->missing('users.data.0.profile_image_path'));
    }

    public function test_the_list_opens_in_the_listing_order_shows_positions_and_sorts_newest_first_on_request(): void
    {
        $this->loginAs('operations-admin');
        $first = User::factory()->create(['name' => 'First Joined']);
        $second = User::factory()->create(['name' => 'Second Joined']);
        $third = User::factory()->create(['name' => 'Third Joined']);
        // Website display order (moved by admins): second, third, first.
        DB::table('users')->where('id', $second->id)->update(['order_number' => 1]);
        DB::table('users')->where('id', $third->id)->update(['order_number' => 2]);
        DB::table('users')->where('id', $first->id)->update(['order_number' => 3]);

        // Default: the listing order (the view where rows can be moved), with each row's listing position.
        $this->get('/admin/users')->assertOk()->assertInertia(fn ($page) => $page
            ->where('sorting', ['sort' => 'order_number', 'direction' => 'asc'])
            ->where('users.data.0.id', $second->id)
            ->where('users.data.0.orderNumber', 1)
            ->where('users.data.1.id', $third->id)
            ->where('users.data.1.orderNumber', 2)
            ->where('users.data.2.id', $first->id)
            ->where('users.data.2.orderNumber', 3)
            ->where('ordering', ['previousUserId' => null, 'nextUserId' => null]));

        $this->get('/admin/users?sort=created_at&direction=desc')->assertOk()->assertInertia(fn ($page) => $page
            ->where('sorting', ['sort' => 'created_at', 'direction' => 'desc'])
            ->where('users.data.0.id', $third->id)
            ->where('users.data.1.id', $second->id)
            ->where('users.data.2.id', $first->id));

        $this->get('/admin/users?sort=order_number&direction=desc')->assertOk()->assertInertia(fn ($page) => $page
            ->where('users.data.0.id', $first->id)
            ->where('users.data.2.id', $second->id));

        $this->get('/admin/users?sort=nope')->assertSessionHasErrors('sort');
    }

    public function test_the_edit_page_sets_a_unique_website_listing_position(): void
    {
        $this->loginAs('operations-admin');
        [$a, $b, $c] = collect(['Ava', 'Bea', 'Cara'])->map(fn (string $name): User => User::factory()->create(['name' => $name]))->all();
        DB::table('users')->where('id', $a->id)->update(['order_number' => 10]);
        DB::table('users')->where('id', $b->id)->update(['order_number' => 20]);
        DB::table('users')->where('id', $c->id)->update(['order_number' => 30]);
        $form = fn (User $user, array $extra = []): array => [
            'name' => $user->name, 'video_call_enabled' => true, 'audio_call_enabled' => true, 'chat_enabled' => true,
            'reason' => 'Featured placement requested by the team.', ...$extra,
        ];
        $positions = fn (): array => User::query()->whereKey([$a->id, $b->id, $c->id])->orderBy('id')->pluck('order_number')->map(fn ($n): int => (int) $n)->all();

        $this->get('/admin/users/'.$c->id.'/edit')->assertOk()->assertInertia(fn ($page) => $page
            ->where('user.displayPosition', 30)
            ->where('user.nextFreePosition', 31));

        // A free position: only this member changes (a position-only save is allowed).
        $this->patch('/admin/users/'.$c->id, $form($c, ['display_position' => 5]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([10, 20, 5], $positions());
        $audit = AdminAuditLog::query()->where('action', 'users.reordered')->latest('id')->firstOrFail();
        $this->assertSame((string) $c->id, (string) $audit->subject_id);
        $this->get('/admin/users/'.$c->id)->assertInertia(fn ($page) => $page->where('details.account.orderNumber', 5));

        // A position another member has: refused with a message naming that member; nothing is saved.
        $this->patch('/admin/users/'.$c->id, $form($c, ['display_position' => 20, 'city' => 'Kochi']))
            ->assertSessionHasErrors(['display_position' => 'Listing position 20 is already used by Bea (#'.$b->id.'). Choose a different position.']);
        $this->assertSame([10, 20, 5], $positions());
        $this->assertNotSame('Kochi', $c->fresh()->profile?->city);

        // Keeping one's own position, or leaving the field out, changes nothing.
        $this->patch('/admin/users/'.$a->id, $form($a, ['display_position' => 10, 'name' => 'Ava Renamed']))->assertSessionHasNoErrors();
        $this->patch('/admin/users/'.$b->id, $form($b, ['name' => 'Bea Renamed']))->assertSessionHasNoErrors();
        $this->assertSame([10, 20, 5], $positions());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'users.reordered')->count());

        // Not a whole number of 1 or more: a clear message.
        $this->patch('/admin/users/'.$c->id, $form($c, ['display_position' => 0]))
            ->assertSessionHasErrors(['display_position' => 'Enter a listing position from 1 to 99,999,999.']);
        $this->patch('/admin/users/'.$c->id, $form($c, ['display_position' => 'first']))
            ->assertSessionHasErrors(['display_position' => 'The listing position must be a whole number, like 5.']);
        $this->patch('/admin/users/'.$c->id, $form($c, ['display_position' => 1.5]))
            ->assertSessionHasErrors(['display_position' => 'The listing position must be a whole number, like 5.']);
        $this->assertSame([10, 20, 5], $positions());
    }

    public function test_a_new_member_gets_a_listing_position_nobody_uses(): void
    {
        $first = User::factory()->create();
        DB::table('users')->where('id', $first->id)->update(['order_number' => $first->id + 50]);

        $next = User::factory()->create();

        $this->assertSame($first->id + 51, (int) $next->fresh()->order_number);
    }

    public function test_admin_reason_accepts_short_text_but_still_requires_a_value(): void
    {
        $admin = $this->loginAs('operations-admin');
        $user = User::factory()->create(['status' => 'active']);

        $this->patch('/admin/users/'.$user->id.'/status', ['status' => 'suspended', 'reason' => '   '])
            ->assertSessionHasErrors('reason');
        $this->assertSame('active', $user->fresh()->status);

        $this->patch('/admin/users/'.$user->id.'/status', ['status' => 'suspended', 'reason' => 'ok'])
            ->assertSessionHasNoErrors();
        $this->assertSame('suspended', $user->fresh()->status);
    }

    public function test_user_status_change_requires_reason_permission_and_writes_history_and_audit(): void
    {
        $admin = $this->loginAs('operations-admin');
        $user = User::factory()->create(['status' => 'active']);

        $this->patch('/admin/users/'.$user->id.'/status', ['status' => 'suspended', 'reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->assertSame('active', $user->fresh()->status);

        $this->patch('/admin/users/'.$user->id.'/status', [
            'status' => 'suspended',
            'reason' => 'Repeated abusive behavior reported by several members.',
        ])->assertRedirect();

        $this->assertSame('suspended', $user->fresh()->status);
        $this->assertDatabaseHas('user_status_histories', [
            'user_id' => $user->id,
            'admin_user_id' => $admin->id,
            'from_status' => 'active',
            'to_status' => 'suspended',
        ]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'users.status_changed',
            'subject_id' => (string) $user->id,
            'reason' => 'Repeated abusive behavior reported by several members.',
        ]);

        $this->patch('/admin/users/'.$user->id.'/status', [
            'status' => 'active',
            'reason' => 'Access restored after the support review was completed.',
        ])->assertRedirect();

        $this->assertSame('active', $user->fresh()->status);
        $this->assertDatabaseHas('user_status_histories', [
            'user_id' => $user->id,
            'admin_user_id' => $admin->id,
            'from_status' => 'suspended',
            'to_status' => 'active',
        ]);
    }

    public function test_status_change_rejects_noop_and_requires_suspend_permission(): void
    {
        $this->loginAs('operations-admin');
        $user = User::factory()->create(['status' => 'active']);

        $this->patch('/admin/users/'.$user->id.'/status', [
            'status' => 'active',
            'reason' => 'Support requested an account status review.',
        ])->assertSessionHasErrors('status');

        $this->assertSame(0, $user->statusHistories()->count());
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'users.status_changed')->count());

        $this->post('/admin/logout');
        $this->loginAs('customer-support');
        $this->patch('/admin/users/'.$user->id.'/status', [
            'status' => 'suspended',
            'reason' => 'Support requested an account status review.',
        ])->assertForbidden();

        $this->assertSame('active', $user->fresh()->status);
        $this->assertSame(0, $user->statusHistories()->count());
    }

    public function test_admin_setting_a_girl_online_resets_her_missed_call_streak(): void
    {
        $this->loginAs('operations-admin');
        $user = User::factory()->create(['presence_status' => 'offline', 'missed_call_streak' => 2]);
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'girl']);

        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'online',
            'reason' => 'Support requested a manual availability update.',
        ])->assertRedirect();

        $this->assertSame('online', $user->fresh()->presence_status);
        $this->assertSame(0, (int) $user->fresh()->missed_call_streak);
    }

    public function test_admin_can_set_manual_presence_with_reason_and_audit(): void
    {
        $admin = $this->loginAs('operations-admin');
        $user = User::factory()->create();
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'girl']);
        Event::fake([MemberPageUpdated::class]);

        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'offline',
            'reason' => 'Support requested a manual availability update.',
        ])->assertRedirect();

        $this->assertSame('offline', $user->fresh()->presence_status);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0 && $event->audienceRole === 'boy' && in_array('presence', $event->resources, true)
        );
        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'online',
            'reason' => 'Support requested a manual availability update.',
        ])->assertRedirect();

        $this->assertSame('online', $user->fresh()->presence_status);
        // Each change tells the boys' audience and her own open apps (so her status switch updates at once).
        // (Other page hints, such as the in-app "you are offline" notice, may add more events; only the presence ones are counted.)
        $this->assertCount(4, Event::dispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => in_array('presence', $event->resources, true)));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $user->id && $event->audienceRole === null && in_array('presence', $event->resources, true));
        $audit = AdminAuditLog::query()->where('action', 'users.presence_changed')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertSame((string) $user->id, $audit->subject_id);
        $this->assertSame('Support requested a manual availability update.', $audit->reason);
        $this->assertSame(['presence_status' => 'online'], $audit->after_values);

        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'offline',
            'reason' => 'Support requested a manual availability update.',
        ])->assertRedirect();
        $this->assertSame('offline', $user->fresh()->presence_status);
    }

    public function test_manual_presence_requires_a_reason_and_update_permission(): void
    {
        $this->loginAs('operations-admin');
        $user = User::factory()->create();

        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'available',
            'reason' => 'Support requested a manual availability update.',
        ])->assertSessionHasErrors('presence');

        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'online',
            'reason' => '',
        ])->assertSessionHasErrors('reason');
        $this->assertSame('unknown', $user->fresh()->presence_status);

        $this->post('/admin/logout');
        $this->loginAs('customer-support');
        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'online',
            'reason' => 'Support requested a manual availability update.',
        ])->assertForbidden();
        $this->assertSame('unknown', $user->fresh()->presence_status);
    }

    public function test_user_filter_sort_values_are_allowlisted_and_unauthorized_list_access_is_denied(): void
    {
        $this->loginAs('analytics-viewer');
        $this->get('/admin/users')->assertForbidden();

        $this->loginAs('operations-admin');
        $this->get('/admin/users?sort=password&direction=desc')->assertSessionHasErrors('sort');
    }

    public function test_user_analytics_date_window_is_bounded(): void
    {
        $this->loginAs('operations-admin');

        $this->get('/admin/users?from='.now()->subDays(400)->toDateString().'&to='.now()->toDateString())
            ->assertSessionHasErrors('to');
    }

    public function test_super_admin_can_export_filtered_minimized_csv_with_reason_audited(): void
    {
        $admin = $this->loginAs('super-admin');
        User::factory()->create(['name' => '=SUM(1,1)', 'email' => 'private@example.test']);
        User::factory()->create(['name' => 'Excluded member', 'email' => 'excluded@example.test']);

        $response = $this->post('/admin/users/export', [
            'search' => 'SUM',
            'reason' => 'Monthly operations review approved by team lead.',
        ]);

        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=SUM", $csv);
        $this->assertStringNotContainsString('private@example.test', $csv);
        $this->assertStringNotContainsString('excluded@example.test', $csv);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'users.export',
            'reason' => 'Monthly operations review approved by team lead.',
        ]);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'users.export')->firstOrFail()->after_values['row_count']);
    }

    public function test_user_export_requires_permission_and_reason(): void
    {
        $this->loginAs('super-admin');
        $this->from('/admin/users')->post('/admin/users/export', [])->assertSessionHasErrors('reason');

        $this->post('/admin/logout');
        $this->loginAs('operations-admin');
        $this->post('/admin/users/export', ['reason' => 'Authorized operations data review.'])->assertForbidden();
    }

    public function test_a_stale_form_without_switches_never_overwrites_the_girls_own_choice(): void
    {
        $this->loginAs('operations-admin');
        $girl = $this->memberWithSwitches('girl', true, true, true);
        // She turns chat off after the admin's page loaded.
        $girl->forceFill(['chat_enabled' => false])->save();

        $this->patch('/admin/users/'.$girl->id, ['name' => 'Renamed Girl', 'reason' => 'Fixing the displayed name only.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $girl->fresh();
        $this->assertSame('Renamed Girl', $fresh->name);
        $this->assertFalse($fresh->chat_enabled);
        $this->assertTrue($fresh->video_call_enabled);
        $this->assertTrue($fresh->audio_call_enabled);
        $audit = AdminAuditLog::query()->where('action', 'users.updated')->latest('id')->firstOrFail();
        $this->assertSame(['name'], $audit->after_values['changed_fields']);
    }

    public function test_admin_changing_one_switch_keeps_the_others_at_their_stored_values(): void
    {
        $this->loginAs('operations-admin');
        $girl = $this->memberWithSwitches('girl', true, true, false);

        $this->patch('/admin/users/'.$girl->id, ['name' => $girl->name, 'video_call_enabled' => false, 'reason' => 'Video paused for this member.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $girl->fresh();
        $this->assertFalse($fresh->video_call_enabled);
        $this->assertTrue($fresh->audio_call_enabled);
        $this->assertFalse($fresh->chat_enabled);
        $audit = AdminAuditLog::query()->where('action', 'users.updated')->latest('id')->firstOrFail();
        $this->assertSame(['video_call_enabled'], $audit->after_values['changed_fields']);
    }

    public function test_admin_cannot_turn_all_three_switches_off_for_a_girl(): void
    {
        $this->loginAs('operations-admin');
        $girl = $this->memberWithSwitches('girl', true, false, false);

        $this->patch('/admin/users/'.$girl->id, ['name' => 'Should Not Save', 'video_call_enabled' => false, 'reason' => 'Trying to switch everything off.'])
            ->assertSessionHasErrors(['communication' => 'Keep at least one of video calls, audio calls or chat turned on.']);

        $fresh = $girl->fresh();
        $this->assertSame($girl->name, $fresh->name);
        $this->assertTrue($fresh->video_call_enabled);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'users.updated')->count());
    }

    public function test_boys_may_have_all_switches_off(): void
    {
        $this->loginAs('operations-admin');
        $boy = $this->memberWithSwitches('boy', true, true, true);

        $this->patch('/admin/users/'.$boy->id, [
            'name' => $boy->name, 'video_call_enabled' => false, 'audio_call_enabled' => false, 'chat_enabled' => false,
            'reason' => 'Boy switches turned off by request.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $boy->fresh();
        $this->assertFalse($fresh->video_call_enabled);
        $this->assertFalse($fresh->audio_call_enabled);
        $this->assertFalse($fresh->chat_enabled);
    }

    public function test_a_legacy_all_off_girl_can_still_be_renamed_without_touching_switches(): void
    {
        $this->loginAs('operations-admin');
        $girl = $this->memberWithSwitches('girl', false, false, false);

        $this->patch('/admin/users/'.$girl->id, ['name' => 'Legacy Renamed', 'reason' => 'Name correction only.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Legacy Renamed', $girl->fresh()->name);
    }

    public function test_blank_or_null_switch_values_from_a_multipart_form_are_treated_as_not_sent(): void
    {
        $this->loginAs('operations-admin');
        $girl = $this->memberWithSwitches('girl', true, true, true);
        // She turned chat off after the admin's page loaded.
        $girl->forceFill(['chat_enabled' => false])->save();

        $this->patch('/admin/users/'.$girl->id, [
            'name' => 'Multipart Renamed',
            'video_call_enabled' => '',
            'audio_call_enabled' => null,
            'chat_enabled' => '',
            'reason' => 'Fixing the displayed name only.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $girl->fresh();
        $this->assertSame('Multipart Renamed', $fresh->name);
        $this->assertTrue($fresh->video_call_enabled);
        $this->assertTrue($fresh->audio_call_enabled);
        $this->assertFalse($fresh->chat_enabled);
    }

    public function test_an_explicit_false_switch_is_still_applied_next_to_blank_ones(): void
    {
        $this->loginAs('operations-admin');
        $girl = $this->memberWithSwitches('girl', true, true, true);

        $this->patch('/admin/users/'.$girl->id, [
            'name' => $girl->name,
            'video_call_enabled' => false,
            'audio_call_enabled' => '',
            'chat_enabled' => null,
            'reason' => 'Video paused for this member.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $girl->fresh();
        $this->assertFalse($fresh->video_call_enabled);
        $this->assertTrue($fresh->audio_call_enabled);
        $this->assertTrue($fresh->chat_enabled);
    }

    private function memberWithSwitches(string $accountType, bool $video, bool $audio, bool $chat): User
    {
        $user = User::factory()->create(['video_call_enabled' => $video, 'audio_call_enabled' => $audio, 'chat_enabled' => $chat]);
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => $accountType, 'city' => 'Pune']);

        return $user;
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Admin Test',
            'email' => $roleSlug.'@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'correct-horse-battery-staple',
        ]);

        return $admin;
    }
}
