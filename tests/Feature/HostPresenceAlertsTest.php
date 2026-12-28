<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPresenceChanged;
use App\Jobs\SendHostOnlineBroadcastChunk;
use App\Jobs\SendNotificationPush;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserNotificationOverride;
use App\Services\Notifications\AutomaticNotificationPolicy;
use App\Services\Notifications\HostPresenceAlerts;
use App\Services\Notifications\NotificationPushPayload;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Host presence pushes: the preference API, the automatic "you are offline" listener, and the boys' online fan-out.
 */
final class HostPresenceAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(NotificationTemplateSeeder::class);
        config(['services.fcm.enabled' => true]);
        Cache::flush();
    }

    public function test_a_girl_reads_and_changes_offline_alerts_and_a_boy_neither_sees_nor_sets_it(): void
    {
        $girl = $this->host('offline');
        $this->actingAs($girl)->getJson('/api/v1/notification-preferences')->assertOk()
            ->assertExactJson(['notifications_enabled' => true, 'promotional_notifications_enabled' => true, 'offline_alerts_enabled' => true]);

        $this->patchJson('/api/v1/notification-preferences', ['offline_alerts_enabled' => false])->assertOk()
            ->assertJson(['offline_alerts_enabled' => false, 'notifications_enabled' => true]);
        $this->assertFalse((bool) $girl->profile()->first()->offline_alerts_enabled);
        $this->patchJson('/api/v1/notification-preferences', ['offline_alerts_enabled' => true, 'notifications_enabled' => false])->assertOk()
            ->assertJson(['offline_alerts_enabled' => true, 'notifications_enabled' => false]);
        $this->patchJson('/api/v1/notification-preferences', ['offline_alerts_enabled' => 'maybe'])->assertStatus(422);
        $this->patchJson('/api/v1/notification-preferences', [])->assertStatus(422);

        $boy = $this->boy();
        $this->actingAs($boy)->getJson('/api/v1/notification-preferences')->assertOk()
            ->assertExactJson(['notifications_enabled' => true, 'promotional_notifications_enabled' => true]);
        $this->patchJson('/api/v1/notification-preferences', ['offline_alerts_enabled' => false])->assertStatus(422)->assertJsonValidationErrors('offline_alerts_enabled');
        $this->patchJson('/api/v1/notification-preferences', ['notifications_enabled' => true, 'offline_alerts_enabled' => true])->assertStatus(422);
        $this->patchJson('/api/v1/notification-preferences', ['promotional_notifications_enabled' => false])->assertOk()
            ->assertJson(['notifications_enabled' => true, 'promotional_notifications_enabled' => false])
            ->assertJsonMissingPath('offline_alerts_enabled');
    }

    public function test_the_migration_default_is_on_for_every_profile(): void
    {
        $girl = $this->host('offline');

        $this->assertTrue((bool) DB::table('user_profiles')->where('user_id', $girl->id)->value('offline_alerts_enabled'));
    }

    public function test_an_admin_change_queues_one_offline_alert_with_the_system_display_payload(): void
    {
        Queue::fake([SendNotificationPush::class]);
        $byAdmin = $this->host('offline');
        $this->device($byAdmin);

        event(new MemberPresenceChanged($byAdmin->id, 'online', 'offline', MemberPresenceChanged::SOURCE_ADMIN));

        $this->assertSame(1, NotificationDelivery::query()->where('template_key', 'host_offline_alert')->count());
        Queue::assertPushed(SendNotificationPush::class, 1);
        $delivery = NotificationDelivery::query()->where('user_id', $byAdmin->id)->firstOrFail();
        $this->assertSame('queued', $delivery->push_status);
        $this->assertSame('host.offline_alert', UserNotification::query()->where('user_id', $byAdmin->id)->value('type'));

        $message = app(NotificationPushPayload::class)->forDelivery($delivery->load('notification'), $delivery->notification, true);
        $this->assertSame('notif', $message['data']['kind']);
        $this->assertSame('host_offline_alert', $message['data']['type']);
        $this->assertSame('system', $message['data']['display']);
        $this->assertSame('luvzy_account', $message['data']['ch']);
        $this->assertSame('You are offline', $message['data']['t']);
        $this->assertSame('/home', $message['data']['link']);
        foreach ($message['data'] as $value) {
            $this->assertIsString($value);
        }
    }

    public function test_a_member_made_offline_and_a_session_end_send_nothing_and_do_not_fail(): void
    {
        Queue::fake([SendNotificationPush::class]);
        $girl = $this->host('offline');
        $this->device($girl);

        event(new MemberPresenceChanged($girl->id, 'online', 'offline', MemberPresenceChanged::SOURCE_MEMBER));
        event(new MemberPresenceChanged($girl->id, 'online', 'offline', MemberPresenceChanged::SOURCE_SESSION_ENDED));
        // A missed-calls change has its own notification (host_auto_offline, sent by MissedCallPresenceGuard): never this alert.
        event(new MemberPresenceChanged($girl->id, 'online', 'offline', MemberPresenceChanged::SOURCE_MISSED_CALLS));
        // Going online is never an offline alert, whatever the source.
        event(new MemberPresenceChanged($girl->id, 'offline', 'online', MemberPresenceChanged::SOURCE_ADMIN));

        $this->assertSame(0, NotificationDelivery::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_her_own_switch_a_boy_and_the_policy_each_stop_the_alert(): void
    {
        Queue::fake([SendNotificationPush::class]);
        $off = $this->host('offline');
        $this->device($off);
        $off->profile->forceFill(['offline_alerts_enabled' => false])->save();
        $silent = $this->host('offline');
        $this->device($silent);
        $silent->profile->forceFill(['notifications_enabled' => false])->save();
        $boy = $this->boy();
        $this->device($boy);

        foreach ([$off, $silent, $boy] as $user) {
            event(new MemberPresenceChanged($user->id, 'online', 'offline', MemberPresenceChanged::SOURCE_ADMIN));
        }
        $this->assertSame(0, NotificationDelivery::query()->count());

        $typeOff = $this->host('offline');
        $this->device($typeOff);
        NotificationTemplate::query()->where('key', 'host_offline_alert')->firstOrFail()->forceFill(['enabled' => false])->save();
        event(new MemberPresenceChanged($typeOff->id, 'online', 'offline', MemberPresenceChanged::SOURCE_ADMIN));
        $this->assertSame(0, NotificationDelivery::query()->count(), 'The admin switch for the type stops it too.');
        Queue::assertNothingPushed();
    }

    public function test_an_alert_is_skipped_when_she_is_online_again_by_the_time_it_runs(): void
    {
        Queue::fake([SendNotificationPush::class]);
        $girl = $this->host('online');
        $this->device($girl);

        event(new MemberPresenceChanged($girl->id, 'online', 'offline', MemberPresenceChanged::SOURCE_ADMIN));

        $this->assertSame(0, NotificationDelivery::query()->count());
    }

    public function test_at_most_one_offline_alert_per_host_per_ten_minutes_for_every_path(): void
    {
        Queue::fake([SendNotificationPush::class]);
        $girl = $this->host('offline');
        $this->device($girl);

        event(new MemberPresenceChanged($girl->id, 'online', 'offline', MemberPresenceChanged::SOURCE_ADMIN));
        event(new MemberPresenceChanged($girl->id, 'online', 'offline', MemberPresenceChanged::SOURCE_ADMIN));
        $this->assertSame(HostPresenceAlerts::THROTTLED, app(HostPresenceAlerts::class)->sendOfflineAlert($girl->id), 'The admin button shares the window.');
        $this->assertSame(1, NotificationDelivery::query()->count());

        $this->travel(11)->minutes();
        $this->assertSame(HostPresenceAlerts::SENT, app(HostPresenceAlerts::class)->sendOfflineAlert($girl->id));
        $this->assertSame(2, NotificationDelivery::query()->count());
    }

    public function test_the_online_broadcast_reaches_only_active_opted_in_boys_through_chunked_bulk_jobs(): void
    {
        Queue::fake([SendNotificationPush::class]);
        $host = $this->host('online', 'Meera Das');
        $good = [$this->boy(), $this->boy(), $this->boy()];
        foreach ($good as $boy) {
            $this->device($boy);
        }
        $noDevice = $this->boy();
        $suspended = $this->boy(['status' => 'suspended']);
        $optedOut = $this->boy();
        $optedOut->profile->forceFill(['notifications_enabled' => false])->save();
        $noOffers = $this->boy();
        $noOffers->profile->forceFill(['promotional_notifications_enabled' => false])->save();
        $blocked = $this->boy();
        DB::table('user_interactions')->insert(['user_id' => $blocked->id, 'target_user_id' => $host->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()]);
        $overridden = $this->boy();
        UserNotificationOverride::query()->create(['user_id' => $overridden->id, 'template_key' => 'host_online_broadcast', 'enabled' => false]);
        $otherGirl = $this->host('online');

        $this->assertSame(HostPresenceAlerts::SENT, app(HostPresenceAlerts::class)->queueOnlineBroadcast($host->id));

        $recipients = NotificationDelivery::query()->where('template_key', 'host_online_broadcast')->pluck('user_id')->all();
        $this->assertEqualsCanonicalizing([...array_map(fn (User $u): int => $u->id, $good), $noDevice->id], $recipients);
        foreach ([$suspended, $optedOut, $noOffers, $blocked, $overridden, $otherGirl, $host] as $excluded) {
            $this->assertNotContains($excluded->id, $recipients);
        }
        $this->assertSame('no_device', NotificationDelivery::query()->where('user_id', $noDevice->id)->value('skip_reason'));
        Queue::assertPushed(SendNotificationPush::class, 1);
        Queue::assertPushed(SendNotificationPush::class, fn (SendNotificationPush $job): bool => $job->queue === 'push-bulk' && count($job->deliveryIds) === 3 && $job->queueName === 'push-bulk');

        $row = UserNotification::query()->where('user_id', $good[0]->id)->firstOrFail();
        $this->assertSame('Meera Das is online', $row->title);
        $this->assertSame('host.online', $row->type);
        $this->assertSame($host->id, $row->data['member_id']);
        $this->assertNotNull($row->expires_at);

        $delivery = NotificationDelivery::query()->where('user_id', $good[0]->id)->firstOrFail()->load('notification');
        $message = app(NotificationPushPayload::class)->forDelivery($delivery, $delivery->notification, true, 7200);
        $this->assertSame('notif', $message['data']['kind']);
        $this->assertSame('host_online_broadcast', $message['data']['type']);
        $this->assertSame('system', $message['data']['display']);
        $this->assertSame('luvzy_hosts_online', $message['data']['ch']);
        $this->assertSame('Meera Das is online', $message['data']['t']);
        $this->assertSame('/profile/'.$host->id, $message['data']['link']);
    }

    public function test_the_fan_out_pages_through_every_boy_and_a_rerun_page_never_repeats_a_boy(): void
    {
        Queue::fake([SendNotificationPush::class]);
        $host = $this->host('online');
        $boys = [];
        for ($i = 0; $i < 7; $i++) {
            $boys[] = $this->boy();
        }
        $dedupe = 'host-online:'.$host->id.':run1';

        $this->assertCount(7, $this->page($host, 0, 'run1'));
        $this->assertSame(7, UserNotification::query()->where('dedupe_key', $dedupe)->count());
        $this->page($host, 0, 'run1');
        $this->assertSame(7, UserNotification::query()->where('dedupe_key', $dedupe)->count(), 'A re-run of the same page finds nobody new.');
        $this->assertSame(7, NotificationDelivery::query()->count());
        $this->travel(61)->minutes();
        $this->assertCount(3, $this->page($host, (int) $boys[3]->id, 'run2'), 'The cursor skips ids up to afterId.');
    }

    public function test_the_broadcast_is_blocked_by_the_master_switch_the_type_switch_and_a_host_who_is_not_reachable(): void
    {
        Queue::fake([SendNotificationPush::class]);
        $this->boy();
        $offline = $this->host('offline');
        $unverified = $this->host('online', null, ['is_verified' => false]);
        $suspended = $this->host('online', null, ['status' => 'suspended']);
        $alerts = app(HostPresenceAlerts::class);

        $this->assertSame(HostPresenceAlerts::NOT_ONLINE, $alerts->queueOnlineBroadcast($offline->id));
        $this->assertSame(HostPresenceAlerts::NOT_ONLINE, $alerts->queueOnlineBroadcast($unverified->id));
        $this->assertSame(HostPresenceAlerts::NOT_ONLINE, $alerts->queueOnlineBroadcast($suspended->id));
        $this->assertSame(HostPresenceAlerts::NOT_A_HOST, $alerts->queueOnlineBroadcast($this->boy()->id));

        $host = $this->host('online');
        NotificationTemplate::query()->where('key', 'host_online_broadcast')->firstOrFail()->forceFill(['enabled' => false])->save();
        $this->assertSame(HostPresenceAlerts::DENIED, $alerts->queueOnlineBroadcast($host->id));
        NotificationTemplate::query()->where('key', 'host_online_broadcast')->firstOrFail()->forceFill(['enabled' => true])->save();
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();
        AutomaticNotificationPolicy::flush();
        $this->assertSame(HostPresenceAlerts::DENIED, $alerts->queueOnlineBroadcast($host->id));
        $this->assertSame(0, NotificationDelivery::query()->count());
    }

    public function test_a_boy_gets_at_most_one_online_broadcast_per_sixty_minutes_across_hosts(): void
    {
        Queue::fake([SendNotificationPush::class]);
        $first = $this->host('online');
        $second = $this->host('online');
        $boy = $this->boy();

        $this->page($first, 0, 'a');
        $this->page($second, 0, 'b');
        $this->assertSame(1, UserNotification::query()->where('user_id', $boy->id)->where('template_key', 'host_online_broadcast')->count(), 'The second host is skipped inside the window.');

        $this->travel(61)->minutes();
        $this->page($second, 0, 'c');
        $this->assertSame(2, UserNotification::query()->where('user_id', $boy->id)->where('template_key', 'host_online_broadcast')->count());
    }

    public function test_a_member_without_a_profile_row_is_asked_for_a_birth_date_and_no_row_is_created(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->patchJson('/api/v1/notification-preferences', ['notifications_enabled' => 'maybe'])
            ->assertForbidden()->assertJsonPath('code', 'date_of_birth_required');
        $this->assertSame(0, DB::table('user_profiles')->where('user_id', $user->id)->count());
    }

    /** @return list<int> boy ids the page stored for */
    private function page(User $host, int $afterId, string $run): array
    {
        SendHostOnlineBroadcastChunk::dispatchSync($host->id, $afterId, $run);

        return NotificationDelivery::query()
            ->whereIn('user_notification_id', UserNotification::query()->where('dedupe_key', 'host-online:'.$host->id.':'.$run)->pluck('id'))
            ->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @param  array<string, mixed>  $attributes */
    private function host(string $presence, ?string $name = null, array $attributes = []): User
    {
        $user = User::factory()->acceptedHostTerms()->create(['name' => $name ?? fake()->name()]);
        $user->forceFill($attributes + ['presence_status' => $presence, 'status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => 'girl', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user;
    }

    /** @param  array<string, mixed>  $attributes */
    private function boy(array $attributes = []): User
    {
        $user = User::factory()->create();
        $user->forceFill($attributes + ['status' => 'active'])->save();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user;
    }

    private function device(User $user): PushDevice
    {
        $token = $user->createToken('app')->accessToken;

        return PushDevice::query()->create([
            'user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_repeat('A', 22).$user->id, 'platform' => 'android', 'last_seen_at' => now(),
        ]);
    }
}
