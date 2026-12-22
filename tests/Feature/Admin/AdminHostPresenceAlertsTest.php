<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Jobs\SendHostOnlineBroadcastChunk;
use App\Jobs\SendNotificationPush;
use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\NotificationDelivery;
use App\Models\PushDevice;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The Hosts-list buttons "Notify boys" and "Remind host (offline)": permission, guards, throttles, audit, and what runs.
 */
final class AdminHostPresenceAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AdminAccessSeeder::class, NotificationTemplateSeeder::class]);
        config(['services.fcm.enabled' => true]);
        Cache::flush();
    }

    public function test_notify_online_queues_the_bulk_fan_out_audits_it_and_a_second_click_is_throttled(): void
    {
        $this->loginAs('super-admin');
        $host = $this->host('online', 'Meera Das');
        $boy = $this->boy();
        $this->device($boy);
        $girl = $this->host('online');

        Queue::fake([SendHostOnlineBroadcastChunk::class]);
        $this->post("/admin/users/{$host->id}/notify-online")->assertRedirect()->assertSessionHas('success');
        Queue::assertPushed(SendHostOnlineBroadcastChunk::class, fn (SendHostOnlineBroadcastChunk $job): bool => $job->hostId === $host->id && $job->queue === 'push-bulk' && $job->afterId === 0);
        $log = AdminAuditLog::query()->where('action', 'users.online_broadcast_queued')->firstOrFail();
        $this->assertSame((string) $host->id, $log->subject_id);

        $this->post("/admin/users/{$host->id}/notify-online")->assertRedirect()->assertSessionHas('error');
        Queue::assertPushed(SendHostOnlineBroadcastChunk::class, 1);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'users.online_broadcast_queued')->count());

        // Another host is not throttled by hers; after 30 minutes hers is free again.
        $this->post("/admin/users/{$girl->id}/notify-online")->assertSessionHas('success');
        $this->travel(31)->minutes();
        $this->post("/admin/users/{$host->id}/notify-online")->assertSessionHas('success');
        Queue::assertPushed(SendHostOnlineBroadcastChunk::class, 3);
    }

    public function test_notify_online_really_delivers_to_boys_on_the_bulk_queue_and_never_to_girls(): void
    {
        $this->loginAs('super-admin');
        $host = $this->host('online', 'Meera Das');
        $boy = $this->boy();
        $this->device($boy);
        $otherGirl = $this->host('online');
        Queue::fake([SendNotificationPush::class]);

        $this->post("/admin/users/{$host->id}/notify-online")->assertSessionHas('success');

        $this->assertSame([$boy->id], NotificationDelivery::query()->where('template_key', 'host_online_broadcast')->pluck('user_id')->all());
        $this->assertNotContains($otherGirl->id, NotificationDelivery::query()->pluck('user_id')->all());
        Queue::assertPushed(SendNotificationPush::class, fn (SendNotificationPush $job): bool => $job->queue === 'push-bulk');
    }

    public function test_notify_online_needs_an_online_active_verified_host(): void
    {
        $this->loginAs('super-admin');
        Queue::fake([SendHostOnlineBroadcastChunk::class]);
        foreach ([$this->host('offline'), $this->host('online', null, ['is_verified' => false]), $this->host('online', null, ['status' => 'suspended']), $this->boy()] as $user) {
            $this->post("/admin/users/{$user->id}/notify-online")->assertRedirect()->assertSessionHas('error');
        }
        Queue::assertNothingPushed();
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'users.online_broadcast_queued')->count());
    }

    public function test_notify_online_needs_the_campaign_permission(): void
    {
        $host = $this->host('online');
        Queue::fake([SendHostOnlineBroadcastChunk::class]);

        $this->loginAs('operations-admin');
        $this->post("/admin/users/{$host->id}/notify-online")->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_notify_online_is_guarded_by_recent_mfa_like_a_campaign(): void
    {
        $route = app('router')->getRoutes()->getByName('admin.users.notify-online');
        $this->assertContains('admin.mfa.recent', $route->gatherMiddleware());
        $this->assertContains('admin.permission:notifications.templates.manage', $route->gatherMiddleware());
    }

    public function test_notify_offline_reminds_an_offline_host_audits_it_and_shares_the_ten_minute_window(): void
    {
        $this->loginAs('operations-admin');
        $host = $this->host('offline', 'Meera Das');
        $this->device($host);
        Queue::fake([SendNotificationPush::class]);

        $this->post("/admin/users/{$host->id}/notify-offline")->assertRedirect()->assertSessionHas('success');
        $this->assertSame(1, NotificationDelivery::query()->where('template_key', 'host_offline_alert')->where('user_id', $host->id)->count());
        Queue::assertPushed(SendNotificationPush::class, 1);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'users.offline_alert_sent')->where('subject_id', (string) $host->id)->count());

        $this->post("/admin/users/{$host->id}/notify-offline")->assertRedirect()->assertSessionHas('error');
        $this->assertSame(1, NotificationDelivery::query()->count());
        $this->travel(11)->minutes();
        $this->post("/admin/users/{$host->id}/notify-offline")->assertSessionHas('success');
        $this->assertSame(2, NotificationDelivery::query()->count());
    }

    public function test_notify_offline_is_refused_for_an_online_host_a_host_who_turned_alerts_off_and_a_boy(): void
    {
        $this->loginAs('operations-admin');
        $online = $this->host('online');
        $off = $this->host('offline');
        $off->profile->forceFill(['offline_alerts_enabled' => false])->save();
        Queue::fake([SendNotificationPush::class]);

        foreach ([$online, $off, $this->boy()] as $user) {
            $this->post("/admin/users/{$user->id}/notify-offline")->assertRedirect()->assertSessionHas('error');
        }
        $this->assertSame(0, NotificationDelivery::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_notify_offline_needs_the_users_update_permission(): void
    {
        $host = $this->host('offline');
        $this->loginAs('customer-support');

        $this->post("/admin/users/{$host->id}/notify-offline")->assertForbidden();
        $this->assertSame(0, NotificationDelivery::query()->count());
    }

    public function test_the_hosts_list_carries_presence_and_the_offline_alert_flag_without_extra_queries(): void
    {
        $this->loginAs('super-admin');
        $off = $this->host('offline', 'Alpha');
        $off->profile->forceFill(['offline_alerts_enabled' => false])->save();
        $this->host('online', 'Beta');

        $this->get('/admin/hosts')->assertOk()->assertInertia(fn ($page) => $page
            ->where('can.notifyBoys', true)
            ->where('can.remindOffline', true)
            ->where('users.data', fn ($rows): bool => collect($rows)->contains(fn ($row): bool => $row['name'] === 'Alpha' && $row['presenceStatus'] === 'offline' && $row['offlineAlertsEnabled'] === false)
                && collect($rows)->contains(fn ($row): bool => $row['name'] === 'Beta' && $row['presenceStatus'] === 'online' && $row['offlineAlertsEnabled'] === true)));

        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/admin/hosts')->assertOk();

            return count(DB::getQueryLog());
        };
        $few = $queries();
        for ($i = 0; $i < 4; $i++) {
            $this->host('offline');
        }
        $this->assertSame($few, $queries(), 'The list must not run extra queries per host.');
    }

    /** @param  array<string, mixed>  $attributes */
    private function host(string $presence, ?string $name = null, array $attributes = []): User
    {
        $user = User::factory()->acceptedHostTerms()->create(['name' => $name ?? fake()->name()]);
        $user->forceFill($attributes + ['presence_status' => $presence, 'status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => 'girl', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user;
    }

    private function boy(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => 'active'])->save();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user;
    }

    private function device(User $user): void
    {
        $token = $user->createToken('app')->accessToken;
        PushDevice::query()->create(['user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_repeat('B', 22).$user->id, 'platform' => 'android', 'last_seen_at' => now()]);
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Presence Admin',
            'email' => $roleSlug.'@presence.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
