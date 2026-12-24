<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendCallPush;
use App\Jobs\SendNotificationPush;
use App\Models\CallSession;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserNotification;
use App\Models\UserNotificationOverride;
use App\Services\Calls\CalleeReachability;
use App\Services\Calls\CallPushMessages;
use App\Services\Notifications\AutomaticNotificationPolicy;
use App\Services\Notifications\NotificationDeliveryStats;
use App\Services\Notifications\NotificationPushPayload;
use App\Services\Push\FcmAccessTokenProvider;
use App\Services\Push\FcmClient;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Trigger wiring: Incoming Call (push gate only) and Missed Call (dispatcher) through the real call flow. */
final class AutomaticTriggerCallsTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const FCM = 'https://fcm.googleapis.com/v1/projects/proj-1/messages:send';

    private User $boy;

    private User $girl;

    private int $fcmStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        $this->seed(NotificationTemplateSeeder::class);
        config(['services.fcm.enabled' => true, 'services.fcm.project_id' => 'proj-1']);
        $this->app->instance(FcmAccessTokenProvider::class, new class implements FcmAccessTokenProvider
        {
            public function token(): string
            {
                return 'bearer-abc';
            }

            public function forget(): void {}
        });
        $this->app->forgetInstance(FcmClient::class);
        Http::fake([self::FCM => fn () => Http::response(['name' => 'ok'], $this->fcmStatus)]);
        Queue::fake();

        $this->boy = $this->boy(500);
        $this->girl = $this->girl();
        $token = $this->girl->createToken('app')->accessToken;
        PushDevice::query()->create(['user_id' => $this->girl->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_AAAAAAAAAAAAAAAAAAAAAA', 'platform' => 'android', 'last_seen_at' => now()]);
    }

    public function test_an_allowed_incoming_call_dispatches_the_push_with_a_delivery_row_and_no_inbox_row(): void
    {
        $id = $this->ring();

        $delivery = NotificationDelivery::query()->where('user_id', $this->girl->id)->where('template_key', 'incoming_call')->sole();
        $this->assertNull($delivery->user_notification_id);
        $this->assertSame('queued', $delivery->push_status);
        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->callId === $id && $job->kind === SendCallPush::KIND_INCOMING && $job->deliveryId === $delivery->id);
        $this->assertSame(0, UserNotification::query()->where('user_id', $this->girl->id)->count());

        // The job moves the row to accepted once FCM answers 2xx.
        (new SendCallPush($id, SendCallPush::KIND_INCOMING, [], 1, $delivery->id))->handle(app(FcmClient::class), app(CallPushMessages::class));
        $delivery->refresh();
        $this->assertSame('accepted', $delivery->push_status);
        $this->assertSame(1, $delivery->devices_accepted);
        $this->assertNotNull($delivery->accepted_at);
    }

    public function test_the_incoming_delivery_is_push_only_and_never_counted_as_stored(): void
    {
        $id = $this->ring();

        $delivery = NotificationDelivery::query()->where('template_key', 'incoming_call')->sole();
        $this->assertSame('none', $delivery->in_app_status);
        $this->assertSame($id, $delivery->call_session_id);
        $this->assertSame(0, app(NotificationDeliveryStats::class)->forAutomatic(['incoming_call'])['incoming_call']['stored']);
    }

    public function test_the_incoming_push_still_goes_out_when_recording_its_delivery_row_fails(): void
    {
        NotificationDelivery::creating(static function (): void {
            throw new RuntimeException('statistics table unavailable');
        });

        $id = $this->ring();

        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->callId === $id && $job->kind === SendCallPush::KIND_INCOMING && $job->deliveryId === null);
        $this->assertSame(CallSession::STATUS_RINGING, CallSession::query()->findOrFail($id)->status);
    }

    public function test_with_the_master_off_misses_count_with_or_without_recent_activity_and_nothing_is_skipped(): void
    {
        // The incoming push is essential, so a master-off policy never denies it: there is no policy-denied exemption to hide behind.
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();
        $this->girl->forceFill(['last_seen_at' => now()->subDay()])->save();

        foreach (['call-key-000101', 'call-key-000102', 'call-key-000103'] as $key) {
            $caller = $this->boy(500);
            $id = (int) $this->startVideoCall($caller, $this->girl, $key)['call']['id'];
            $this->travel(46)->seconds();
            // The caller's poll applies the timeout (her own request would record activity).
            $this->actingAs($caller)->getJson("/api/v1/calls/{$id}")->assertOk();
        }

        $this->assertSame('offline', $this->girl->fresh()->presence_status);
        $this->assertSame(0, NotificationDelivery::query()->where('template_key', 'incoming_call')->where('push_status', 'skipped')->count());
        $this->assertSame(3, NotificationDelivery::query()->where('template_key', 'incoming_call')->count());
    }

    public function test_misses_with_the_master_off_still_set_an_active_girl_offline(): void
    {
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();

        foreach (['call-key-000111', 'call-key-000112', 'call-key-000113'] as $key) {
            $caller = $this->boy(500); // any caller counts, the same one included
            $this->girl->forceFill(['last_seen_at' => now()])->save();
            $id = (int) $this->startVideoCall($caller, $this->girl, $key)['call']['id'];
            $this->travel(46)->seconds();
            // The caller's poll applies the timeout: her own late accept or read never counts as a miss.
            $this->actingAs($caller)->getJson("/api/v1/calls/{$id}")->assertOk();
        }

        $this->assertSame('offline', $this->girl->fresh()->presence_status);
    }

    public function test_a_miss_after_the_girl_blocked_the_boy_writes_no_missed_call_notification(): void
    {
        $id = $this->ring();
        UserInteraction::query()->create(['user_id' => $this->girl->id, 'target_user_id' => $this->boy->id, 'type' => 'block']);
        $this->travel(46)->seconds();
        $this->actingAs($this->girl)->postJson("/api/v1/calls/{$id}/accept");

        $this->assertSame(CallSession::STATUS_MISSED, CallSession::query()->findOrFail($id)->status);
        $this->assertSame(0, UserNotification::query()->where('user_id', $this->girl->id)->where('type', 'call.missed')->count());
    }

    public function test_the_incoming_push_job_records_a_crash_and_a_vanished_call_instead_of_staying_queued(): void
    {
        $id = $this->ring();
        $delivery = NotificationDelivery::query()->where('template_key', 'incoming_call')->sole();

        (new SendCallPush($id, SendCallPush::KIND_INCOMING, [], 1, $delivery->id))->failed(new RuntimeException('timeout'));
        $failed = $delivery->fresh();
        $this->assertSame('failed', $failed->push_status);
        $this->assertSame('job_failed', $failed->fcm_error);

        $other = NotificationDelivery::query()->create(['user_id' => $this->girl->id, 'template_key' => 'incoming_call', 'source' => 'automatic', 'in_app_status' => 'none', 'push_status' => 'queued', 'queued_at' => now()]);
        (new SendCallPush(999999, SendCallPush::KIND_INCOMING, [], 1, $other->id))->handle(app(FcmClient::class), app(CallPushMessages::class));
        $this->assertSame('skipped', $other->fresh()->push_status);
        $this->assertSame('call_gone', $other->fresh()->skip_reason);
    }

    public function test_the_member_notifications_switch_never_shows_incoming_calls_as_denied(): void
    {
        $this->girl->profile()->update(['notifications_enabled' => false]);

        $state = app(AutomaticNotificationPolicy::class)->effectiveFor($this->girl->fresh())['incoming_call'];
        $this->assertTrue($state['allowed']);
        $this->assertNull($state['reason']);
        $this->assertSame('user_opted_out', app(AutomaticNotificationPolicy::class)->effectiveFor($this->girl->fresh())['missed_call']['reason']);
        $this->ring();
        Queue::assertPushed(SendCallPush::class);
    }

    public function test_a_failed_incoming_push_marks_the_delivery_failed_without_touching_the_call(): void
    {
        $id = $this->ring();
        $delivery = NotificationDelivery::query()->where('template_key', 'incoming_call')->sole();
        $this->fcmStatus = 400;

        (new SendCallPush($id, SendCallPush::KIND_INCOMING, [], SendCallPush::MAX_ROUNDS, $delivery->id))->handle(app(FcmClient::class), app(CallPushMessages::class));

        $this->assertSame('failed', $delivery->fresh()->push_status);
        $this->assertSame(CallSession::STATUS_RINGING, CallSession::query()->findOrFail($id)->status);
    }

    /** @return array<string, array{0: callable(self): void, 1: string}> */
    public static function disabledIncomingCall(): array
    {
        return [
            'master off' => [fn (self $t) => NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save(), 'master_off'],
            'type off' => [fn (self $t) => $t->template('incoming_call')->update(['enabled' => false]), 'type_off'],
            'girls off (global)' => [fn (self $t) => NotificationAutomaticSetting::current()->forceFill(['girls_enabled' => false])->save(), 'audience_off'],
            'girls off (template)' => [fn (self $t) => $t->template('incoming_call')->update(['girls_enabled' => false]), 'audience_off'],
            'user override' => [fn (self $t) => UserNotificationOverride::query()->create(['user_id' => $t->girl->id, 'template_key' => 'incoming_call', 'enabled' => false]), 'user_override'],
        ];
    }

    #[DataProvider('disabledIncomingCall')]
    public function test_a_disabled_incoming_call_switch_never_stops_the_push_and_the_delivery_row_is_recorded(callable $disable, string $reason): void
    {
        $disable($this);

        $id = $this->ring();

        $this->assertSame(CallSession::STATUS_RINGING, CallSession::query()->findOrFail($id)->status);
        $delivery = NotificationDelivery::query()->where('user_id', $this->girl->id)->where('template_key', 'incoming_call')->sole();
        $this->assertSame('queued', $delivery->push_status, $reason);
        $this->assertNull($delivery->skip_reason, $reason);
        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->callId === $id && $job->kind === SendCallPush::KIND_INCOMING && $job->deliveryId === $delivery->id);
        $this->assertSame(0, UserNotification::query()->where('user_id', $this->girl->id)->count());

        // Cancel is never gated either: she must stop ringing when the call stops.
        $this->actingAs($this->boy)->postJson("/api/v1/calls/{$id}/cancel")->assertOk();
        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->callId === $id && $job->kind === SendCallPush::KIND_CANCEL);
    }

    public function test_master_off_does_not_beat_an_enabling_override_nor_stop_incoming_calls(): void
    {
        UserNotificationOverride::query()->create(['user_id' => $this->girl->id, 'template_key' => 'incoming_call', 'enabled' => true]);
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();

        $this->ring();

        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->kind === SendCallPush::KIND_INCOMING);
        $this->assertSame('queued', NotificationDelivery::query()->where('template_key', 'incoming_call')->sole()->push_status);
    }

    public function test_an_enabling_override_lifts_the_girls_off_audience_level(): void
    {
        NotificationAutomaticSetting::current()->forceFill(['girls_enabled' => false])->save();
        UserNotificationOverride::query()->create(['user_id' => $this->girl->id, 'template_key' => 'incoming_call', 'enabled' => true]);

        $this->ring();

        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->kind === SendCallPush::KIND_INCOMING);
    }

    public function test_a_member_with_in_app_notifications_off_still_gets_the_incoming_call_push(): void
    {
        $this->girl->profile()->update(['notifications_enabled' => false]);

        $this->ring();

        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->kind === SendCallPush::KIND_INCOMING);
    }

    public function test_before_the_templates_are_seeded_every_trigger_still_works(): void
    {
        NotificationTemplate::withTrashed()->forceDelete();

        $this->miss();

        // Missed call falls back to the lang-key text; the incoming ring still pushes (with a delivery row).
        $this->assertSame('Missed video call', UserNotification::query()->where('user_id', $this->girl->id)->sole()->title);
        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->kind === SendCallPush::KIND_INCOMING);
    }

    public function test_disabling_the_incoming_push_does_not_change_who_is_reachable(): void
    {
        // The push-window clause of the 2026-12-10 decision no longer exists in CalleeReachability (presence only), so
        // there is nothing to drop: she stays reachable and callable whatever the incoming-call switches say.
        $this->template('incoming_call')->update(['enabled' => false]);
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();

        $this->assertTrue(app(CalleeReachability::class)->isReachable($this->girl));
        $this->actingAs($this->boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $this->girl->id, 'idempotency_key' => 'call-key-000009'])->assertCreated();
    }

    public function test_a_missed_call_writes_the_inbox_and_delivery_rows_once_and_the_push_has_no_caller_name(): void
    {
        $this->miss();

        $row = UserNotification::query()->where('user_id', $this->girl->id)->where('type', 'call.missed')->sole();
        $this->assertSame('missed_call', $row->template_key);
        $this->assertSame('Missed call', $row->title);
        $this->assertSame('/calls', $row->data['link']);
        $this->assertSame($this->boy->id, $row->data['caller_id']);
        $this->assertSame('video', $row->data['call_type']);
        $this->assertStringStartsWith('call:', (string) $row->dedupe_key);

        $delivery = NotificationDelivery::query()->where('user_id', $this->girl->id)->where('template_key', 'missed_call')->sole();
        $this->assertSame('stored', $delivery->in_app_status);
        $this->assertSame('queued', $delivery->push_status);
        Queue::assertPushed(SendNotificationPush::class, 1);
        $payload = app(NotificationPushPayload::class)->forDelivery($delivery, $row, true);
        $this->assertSame('You missed a call', $payload['data']['b']);
        $this->assertStringNotContainsString($this->boy->name, json_encode($payload, JSON_THROW_ON_ERROR));

        // A second pass over the same call (the sweeper after the caller's poll) never notifies twice.
        $this->travel(10)->seconds();
        $this->actingAs($this->girl)->postJson('/api/v1/calls/'.$row->data['call_id'].'/accept')->assertConflict();
        $this->assertSame(1, UserNotification::query()->where('user_id', $this->girl->id)->where('type', 'call.missed')->count());
    }

    #[DataProvider('disabledMissedCall')]
    public function test_a_disabled_missed_call_is_skipped_with_the_recorded_reason(callable $disable, string $reason): void
    {
        $disable($this);

        $this->miss();

        $this->assertSame(0, UserNotification::query()->where('user_id', $this->girl->id)->count());
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $this->girl->id)->where('template_key', 'missed_call')->where('skip_reason', $reason)->exists());
    }

    /** @return array<string, array{0: callable(self): void, 1: string}> */
    public static function disabledMissedCall(): array
    {
        return self::disabledIncomingCallFor('missed_call');
    }

    /** @return array<string, array{0: callable(self): void, 1: string}> */
    private static function disabledIncomingCallFor(string $key): array
    {
        return [
            'master off' => [fn (self $t) => NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save(), 'master_off'],
            'type off' => [fn (self $t) => $t->template($key)->update(['enabled' => false]), 'type_off'],
            'girls off' => [fn (self $t) => $t->template($key)->update(['girls_enabled' => false]), 'audience_off'],
            'user override' => [fn (self $t) => UserNotificationOverride::query()->create(['user_id' => $t->girl->id, 'template_key' => $key, 'enabled' => false]), 'user_override'],
        ];
    }

    public function template(string $key): NotificationTemplate
    {
        return NotificationTemplate::query()->where('key', $key)->firstOrFail();
    }

    private function ring(): int
    {
        return (int) $this->startVideoCall($this->boy, $this->girl)['call']['id'];
    }

    /** Rings, lets the ring time out and applies the timeout through the real accept path. */
    private function miss(): void
    {
        $id = $this->ring();
        $this->travel(46)->seconds();
        $this->actingAs($this->girl)->postJson("/api/v1/calls/{$id}/accept")->assertConflict();
        $this->assertSame(CallSession::STATUS_MISSED, CallSession::query()->findOrFail($id)->status);
    }
}
