<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\AdminUsersUpdated;
use App\Http\Middleware\TouchMemberLastSeen;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\CoinPurchase;
use App\Models\HostCallPlan;
use App\Models\StorySetting;
use App\Models\User;
use App\Services\Admin\AdminMfaService;
use App\Services\Wallet\EarningsHoldService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\CompletesWithdrawals;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Every member status change, from any admin page, the website or the app, tells the admin panel (ids and field names only). */
final class AdminUsersRealtimeTest extends TestCase
{
    use CallFixtures;
    use CompletesWithdrawals;
    use RefreshDatabase;

    private const ADMIN_PASSWORD = 'correct-horse-battery-staple';

    private const HOST_TERMS_VERSION = '2026-12-22';

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(AdminAccessSeeder::class);
        $this->bootCallFixtures();
        RateLimiter::clear('host-terms-accept');
    }

    // ---------------------------------------------------------------- the event

    public function test_the_event_contract_dedupes_and_sends_names_only(): void
    {
        $event = new AdminUsersUpdated([3, '3', 4], ['status', 'status', 'order_number']);

        $this->assertSame('users.updated', $event->broadcastAs());
        $this->assertSame('private-Admin.Users', $event->broadcastOn()[0]->name);
        $this->assertSame(['user_ids' => [3, 4], 'fields' => ['status', 'order_number']], $event->broadcastWith());
    }

    public function test_more_than_one_hundred_ids_become_an_empty_list_meaning_refresh_everything(): void
    {
        $this->assertCount(100, (new AdminUsersUpdated(range(1, 100), ['order_number']))->broadcastWith()['user_ids']);
        $this->assertSame([], (new AdminUsersUpdated(range(1, 101), ['order_number']))->broadcastWith()['user_ids']);
        $this->assertSame(['order_number'], (new AdminUsersUpdated(range(1, 101), ['order_number']))->broadcastWith()['fields']);
    }

    // ---------------------------------------------------------------- channel authorisation

    public function test_channel_authorisation_follows_users_view(): void
    {
        $this->useSignedBroadcaster();
        $payload = ['socket_id' => '1234.5678', 'channel_name' => 'private-Admin.Users'];

        $this->postJson('/admin/broadcasting/auth', $payload)->assertUnauthorized();

        $this->login($this->adminWithPermissions(['dashboard.view']));
        $this->postJson('/admin/broadcasting/auth', $payload)->assertForbidden();
    }

    public function test_an_admin_with_users_view_can_subscribe(): void
    {
        $this->useSignedBroadcaster();
        $payload = ['socket_id' => '1234.5678', 'channel_name' => 'private-Admin.Users'];

        $this->login($this->adminWithPermissions(['dashboard.view', 'users.view']));
        $response = $this->postJson('/admin/broadcasting/auth', $payload)->assertOk();
        $this->assertStringStartsWith('test-key:', (string) $response->json('auth'));

        // The contact-requests channel is unchanged: users.view alone does not open it.
        $this->postJson('/admin/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-Admin.ContactRequests'])->assertForbidden();
    }

    public function test_a_password_only_or_stale_session_cannot_subscribe(): void
    {
        config(['admin.mfa.enforced' => true]);
        $boy = $this->boy();
        $this->useSignedBroadcaster();
        $channel = app(Broadcaster::class)->getChannels()[AdminUsersUpdated::CHANNEL];

        $admin = $this->adminWithPermissions(['dashboard.view', 'users.view']);
        $admin->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        $admin = $admin->fresh();
        $session = app('session.store');
        $request = Request::create('/admin/broadcasting/auth', 'POST');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);
        $session->put('admin_password_fingerprint', Auth::guard('admin')->hashPasswordForCookie($admin->getAuthPassword()));

        $this->assertFalse($channel($admin), 'Password only.');

        $session->put(AdminMfaService::SESSION_VERIFIED_AT, time());
        $session->put(AdminMfaService::SESSION_EPOCH, AdminMfaService::epochOf($admin));
        $this->assertTrue($channel($admin), 'Password and MFA.');

        $session->put('admin_password_fingerprint', 'changed');
        $this->assertFalse($channel($admin), 'Stale session.');

        $this->assertFalse($channel($boy), 'A member is never an admin.');
    }

    public function test_a_member_token_cannot_subscribe(): void
    {
        $boy = $this->boy();
        $this->useSignedBroadcaster();
        $payload = ['socket_id' => '1234.5678', 'channel_name' => 'private-Admin.Users'];

        Sanctum::actingAs($boy);
        $this->postJson('/admin/broadcasting/auth', $payload)->assertUnauthorized();
        $this->postJson('/api/broadcasting/auth', $payload)->assertForbidden();

        $this->assertFalse(app(Broadcaster::class)->getChannels()[AdminUsersUpdated::CHANNEL]($boy));
    }

    // ---------------------------------------------------------------- admin pages

    public function test_a_phone_change_is_broadcast_as_a_generic_account_field(): void
    {
        $boy = $this->boy();
        Event::fake([AdminUsersUpdated::class]);

        $boy->forceFill(['phone_number' => '+919876543211', 'name' => 'Renamed'])->save();

        $this->assertUsersEvent($boy->id, 'account');
        $this->assertUsersEvent($boy->id, 'name');
        foreach (Event::dispatched(AdminUsersUpdated::class) as [$event]) {
            $this->assertNotContains('phone_number', $event->fields);
        }
    }

    public function test_admin_status_toggle(): void
    {
        $boy = $this->boy();
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch("/admin/users/{$boy->id}/status", ['status' => 'suspended', 'reason' => 'Repeated abuse reports confirmed.'])->assertRedirect();

        $this->assertUsersEvent($boy->id, 'status');
    }

    public function test_admin_presence_toggle(): void
    {
        $girl = $this->girl();
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch("/admin/users/{$girl->id}/presence", ['presence' => 'offline', 'reason' => 'Member asked to be hidden for now.'])->assertRedirect();

        $this->assertUsersEvent($girl->id, 'presence_status');
    }

    public function test_admin_verification(): void
    {
        $girl = $this->girl();
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch("/admin/users/{$girl->id}/verification", ['is_verified' => false, 'reason' => 'Photo needs a fresh check.'])->assertRedirect();

        $this->assertUsersEvent($girl->id, 'is_verified');
    }

    public function test_admin_explore_visibility(): void
    {
        $girl = $this->girl();
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch("/admin/users/{$girl->id}/explore-visibility", ['explore_visible' => false, 'reason' => 'Profile under review by support.'])->assertRedirect();

        $this->assertUsersEvent($girl->id, 'explore_visible');
    }

    public function test_admin_coin_spending_pause(): void
    {
        $boy = $this->boy();
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch("/admin/users/{$boy->id}/coin-spending", ['coin_spending_paused' => true, 'reason' => 'Chargeback under review by the bank.'])->assertRedirect();

        $this->assertUsersEvent($boy->id, 'coin_spending_paused_at');
    }

    public function test_admin_earnings_hold(): void
    {
        $girl = $this->girl();
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch("/admin/users/{$girl->id}/earnings-hold", ['earnings_held' => true, 'reason' => 'Payment reviewed with the bank.'])->assertRedirect();

        $this->assertUsersEvent($girl->id, 'earnings_held_at');
    }

    public function test_admin_edit_flags_plan_and_profile_city(): void
    {
        $girl = $this->girl();
        $premium = HostCallPlan::query()->where('slug', 'premium')->firstOrFail();
        $this->withdrawal($girl, 5_000_000);
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch('/admin/users/'.$girl->id, [
            'name' => $girl->name,
            'video_call_enabled' => false,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'is_paid_host' => true,
            'host_call_plan_id' => $premium->id,
            'account_type' => 'girl',
            'city' => 'Pune',
            'reason' => 'Approved the Premium host plan assignment.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertUsersEvent($girl->id, 'video_call_enabled');
        $this->assertUsersEvent($girl->id, 'host_call_plan_id');
        $this->assertUsersEvent($girl->id, 'city');
        $this->assertNoValuesInPayloads(['Pune']);
    }

    public function test_admin_edit_renaming_a_member_sends_the_field_name_but_never_the_new_name(): void
    {
        $boy = $this->boy();
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch('/admin/users/'.$boy->id, [
            'name' => 'Zebulon Secretname',
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'reason' => 'Corrected the spelling of the name.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertUsersEvent($boy->id, 'name');
        $this->assertNoValuesInPayloads(['Zebulon', 'Secretname']);
    }

    public function test_admin_reorder(): void
    {
        $boy = $this->boy();
        $girl = $this->girl();
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch('/admin/users/order', ['user_id' => $girl->id, 'target_id' => $boy->id, 'placement' => 'before'])->assertRedirect();

        $this->assertUsersEvent([$girl->id, $boy->id], 'order_number');
    }

    public function test_admin_reorder_names_rows_renumbered_without_moving(): void
    {
        $first = $this->boy();
        $second = $this->boy();
        $third = $this->boy();
        foreach ([$first->id => 10, $second->id => 20, $third->id => 30] as $id => $order) {
            DB::table('users')->where('id', $id)->update(['order_number' => $order]);
        }
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch('/admin/users/order', ['user_id' => $third->id, 'target_id' => $second->id, 'placement' => 'before'])->assertRedirect();

        // The first row keeps its place but is renumbered 10 -> 1, so an open Show or Edit page for it must refresh too.
        $this->assertSame(1, (int) $first->fresh()->order_number);
        $this->assertUsersEvent([$first->id, $second->id, $third->id], 'order_number');
    }

    public function test_a_newly_created_profile_is_broadcast_with_its_field_names(): void
    {
        $member = User::factory()->create(['status' => 'active']);
        Event::fake([AdminUsersUpdated::class]);

        $member->profile()->create(['account_type' => 'boy', 'city' => 'Pune']);

        $this->assertUsersEvent($member->id, 'city');
        $this->assertUsersEvent($member->id, 'account_type');
        $this->assertNoValuesInPayloads(['Pune']);
    }

    public function test_the_edit_page_display_position(): void
    {
        $boy = $this->boy();
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch('/admin/users/'.$boy->id, [
            'name' => $boy->name,
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'display_position' => 4321,
            'reason' => 'Featured placement requested by the team.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(4321, (int) $boy->fresh()->order_number);
        $this->assertUsersEvent($boy->id, 'order_number');
        $this->assertNoValuesInPayloads(['4321']);
    }

    public function test_admin_photo_review(): void
    {
        Storage::fake('local');
        $girl = $this->girl();
        $girl->forceFill(['pending_profile_image_path' => 'user-profile-images/'.$girl->id.'/submissions/new.jpg', 'profile_image_moderation_status' => 'pending'])->save();
        Storage::disk('local')->put('user-profile-images/'.$girl->id.'/submissions/new.jpg', 'x');
        $this->login($this->superAdmin());
        Event::fake([AdminUsersUpdated::class]);

        $this->patch('/admin/profile-image-reviews/'.$girl->id, ['decision' => 'approved', 'reason' => 'The photo is clear and allowed.'])->assertRedirect();

        $this->assertUsersEvent($girl->id, 'profile_image_moderation_status');
        $this->assertUsersEvent($girl->id, 'pending_profile_image_path');
        $this->assertUsersEvent($girl->id, 'profile_image_path');
    }

    // ---------------------------------------------------------------- member website and app

    public function test_member_presence_on_the_website_and_in_the_app(): void
    {
        $girl = $this->girl();
        Event::fake([AdminUsersUpdated::class]);

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();
        $this->assertUsersEvent($girl->id, 'presence_status');

        Event::fake([AdminUsersUpdated::class]);
        Auth::forgetGuards();
        $token = $girl->createToken('luvzy-mobile')->plainTextToken;
        $this->withToken($token)->patchJson('/api/mobile/v1/home/presence', ['online' => true])->assertOk();
        $this->assertUsersEvent($girl->id, 'presence_status');
    }

    public function test_member_communication_settings_save(): void
    {
        $girl = $this->girl();
        Event::fake([AdminUsersUpdated::class]);
        Sanctum::actingAs($girl);

        $this->patchJson('/api/v1/home/communication', ['video_call_enabled' => false, 'audio_call_enabled' => true, 'chat_enabled' => true])->assertOk();

        $this->assertUsersEvent($girl->id, 'video_call_enabled');
    }

    public function test_member_profile_update(): void
    {
        $boy = $this->boy();
        Event::fake([AdminUsersUpdated::class]);
        Sanctum::actingAs($boy);

        $this->patchJson('/api/v1/home/profile', [
            'date_of_birth' => now()->subYears(30)->toDateString(),
            'city' => 'Mumbai',
            'bio' => 'A private bio text.',
        ])->assertOk();

        $this->assertUsersEvent($boy->id, 'city');
        $this->assertUsersEvent($boy->id, 'bio');
        $this->assertUsersEvent($boy->id, 'date_of_birth');
        $this->assertNoValuesInPayloads(['Mumbai', 'private bio']);
    }

    public function test_account_deletion(): void
    {
        $boy = $this->boy();
        $token = $boy->createToken('luvzy-mobile')->plainTextToken;
        Event::fake([AdminUsersUpdated::class]);

        $this->withToken($token)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertSuccessful();

        $this->assertUsersEvent($boy->id, 'status');
    }

    public function test_host_terms_acceptance(): void
    {
        $girl = User::factory()->create();
        $girl->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $girl->profile()->create(['account_type' => 'girl', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);
        Event::fake([AdminUsersUpdated::class]);

        $this->actingAs($girl->fresh())->postJson('/api/v1/host-terms/acceptance', ['version' => self::HOST_TERMS_VERSION, 'accepted' => true])->assertOk();

        $this->assertUsersEvent($girl->id, 'host_terms');
    }

    public function test_profile_photo_submission(): void
    {
        Storage::fake('local');
        $girl = $this->girl();
        StorySetting::current()->forceFill(['media_review_required' => true])->save();
        Event::fake([AdminUsersUpdated::class]);
        Auth::forgetGuards();

        $this->actingAs($girl, 'web')->post('/api/v1/home/profile/photo', ['profile_image' => UploadedFile::fake()->image('me.jpg', 600, 600)], ['Accept' => 'application/json'])
            ->assertStatus(202);

        $this->assertUsersEvent($girl->id, 'pending_profile_image_path');
        $this->assertUsersEvent($girl->id, 'profile_image_moderation_status');
    }

    // ---------------------------------------------------------------- jobs and services

    public function test_missed_call_auto_offline(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        // Each caller counts once per streak, so the three ring-outs come from three different members.
        $this->missed($boy, $girl);
        $this->missed($this->boy(1000), $girl);
        Event::fake([AdminUsersUpdated::class]);

        $this->missed($this->boy(1000), $girl);

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertUsersEvent($girl->id, 'presence_status');
    }

    public function test_automatic_earnings_hold_and_chargeback_spending_pause(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        // The buyer's coins reached this host: a call she was paid for after the purchase.
        $callId = $this->startVideoCall($boy, $girl)['call']['id'];
        CallSession::query()->whereKey($callId)->update(['coins_charged' => 40]);
        $purchase = (new CoinPurchase)->forceFill(['id' => 999, 'user_id' => $boy->id]);
        $service = app(EarningsHoldService::class);
        Event::fake([AdminUsersUpdated::class]);

        $this->assertSame([$girl->id], $service->holdHostsPaidBy($purchase, 'A payment that funded your earnings is under a chargeback.'));
        $this->assertNotNull($girl->fresh()->earnings_held_at);
        $this->assertUsersEvent($girl->id, 'earnings_held_at');

        $service->pauseBuyerSpending($purchase);
        $this->assertUsersEvent($boy->id, 'coin_spending_paused_at');
    }

    // ---------------------------------------------------------------- negatives

    public function test_a_last_seen_heartbeat_sends_nothing(): void
    {
        $boy = $this->boy();
        $boy->forceFill(['last_seen_at' => now()->subHour()])->save();
        $boy = $boy->fresh();
        Event::fake([AdminUsersUpdated::class]);

        $request = Request::create('/api/v1/home/presence', 'GET');
        $request->setUserResolver(fn () => $boy);
        app(TouchMemberLastSeen::class)->handle($request, fn () => new Response);

        $this->assertTrue($boy->fresh()->last_seen_at->gt(now()->subMinute()), 'The heartbeat did write.');
        Event::assertNotDispatched(AdminUsersUpdated::class);
    }

    public function test_columns_outside_the_allowlist_send_nothing(): void
    {
        $boy = $this->boy();
        Event::fake([AdminUsersUpdated::class]);

        $boy->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
        $boy->forceFill(['remember_token' => 'abc'])->save();
        $boy->forceFill(['password' => Hash::make('another-password-123')])->save();
        $boy->touch();

        Event::assertNotDispatched(AdminUsersUpdated::class);
    }

    public function test_nothing_is_sent_when_the_transaction_rolls_back_and_one_event_when_it_commits(): void
    {
        // The real dispatcher, so the after-commit deferral is exercised (Event::fake would record at once).
        $boy = $this->boy();
        $received = [];
        Event::listen(AdminUsersUpdated::class, function (AdminUsersUpdated $event) use (&$received): void {
            $received[] = $event;
        });

        try {
            DB::transaction(function () use ($boy): void {
                $boy->forceFill(['status' => 'suspended'])->save();
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $received);
        $this->assertSame('active', $boy->fresh()->status);

        DB::transaction(fn () => $boy->fresh()->forceFill(['status' => 'suspended'])->save());
        $this->assertCount(1, $received);
        $this->assertSame(['status'], $received[0]->fields);
    }

    // ---------------------------------------------------------------- helpers

    /** @param int|list<int> $ids */
    private function assertUsersEvent(int|array $ids, string $field): void
    {
        $ids = (array) $ids;
        $matching = Event::dispatched(AdminUsersUpdated::class, fn (AdminUsersUpdated $event): bool => in_array($field, $event->fields, true) && array_diff($ids, $event->userIds) === []);
        $this->assertNotEmpty($matching->all(), 'No AdminUsersUpdated for ['.implode(',', $ids).'] with field '.$field.'.');

        foreach (Event::dispatched(AdminUsersUpdated::class) as [$event]) {
            $payload = $event->broadcastWith();
            $this->assertSame(['user_ids', 'fields'], array_keys($payload));
            $this->assertContainsOnly('int', $payload['user_ids']);
            $this->assertContainsOnly('string', $payload['fields']);
            $this->assertSame('users.updated', $event->broadcastAs());
        }
    }

    /** @param list<string> $values */
    private function assertNoValuesInPayloads(array $values): void
    {
        foreach (Event::dispatched(AdminUsersUpdated::class) as [$event]) {
            $json = json_encode($event->broadcastWith(), JSON_THROW_ON_ERROR);
            foreach ($values as $value) {
                $this->assertStringNotContainsStringIgnoringCase($value, $json);
            }
        }
    }

    private function missed(User $boy, User $girl): CallSession
    {
        $id = $this->startVideoCall($boy, $girl, 'call-key-'.str_pad((string) ++$this->keys, 6, '0', STR_PAD_LEFT))['call']['id'];
        $this->travel(46)->seconds();
        // Reading the call applies the ring timeout, exactly as either app's poll does.
        $this->actingAs($boy)->getJson("/api/v1/calls/{$id}")->assertOk()->assertJsonPath('data.call.status', 'missed');

        return CallSession::query()->findOrFail($id);
    }

    private function useSignedBroadcaster(): void
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
            'broadcasting.connections.pusher.options.cluster' => 'mt1',
        ]);
        Broadcast::purge();
        require base_path('routes/channels.php');
    }

    private function superAdmin(): AdminUser
    {
        return $this->adminWithRole('super-admin');
    }

    private function adminWithRole(string $roleSlug): AdminUser
    {
        $admin = $this->createAdmin();
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));

        return $admin;
    }

    /** @param list<string> $permissions */
    private function adminWithPermissions(array $permissions): AdminUser
    {
        $admin = $this->createAdmin();
        $role = AdminRole::query()->create(['name' => 'Limited '.uniqid(), 'slug' => 'limited-'.uniqid()]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', $permissions)->pluck('id'));
        $admin->roles()->attach($role->id);

        return $admin;
    }

    private function createAdmin(): AdminUser
    {
        return AdminUser::query()->create([
            'name' => 'Realtime Administrator',
            'email' => 'admin'.uniqid().'@example.test',
            'password' => Hash::make(self::ADMIN_PASSWORD),
        ]);
    }

    private function login(AdminUser $admin): void
    {
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::ADMIN_PASSWORD])->assertRedirect();
    }
}
