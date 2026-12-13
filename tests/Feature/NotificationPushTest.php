<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendNotificationPush;
use App\Models\NotificationDelivery;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Notifications\NotificationPushPayload;
use App\Services\Push\FcmAccessTokenProvider;
use App\Services\Push\FcmClient;
use App\Services\Push\FcmResult;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class NotificationPushTest extends TestCase
{
    use RefreshDatabase;

    private const FCM = 'https://fcm.googleapis.com/v1/projects/proj-1/messages:send';

    /** @var list<callable(): mixed> FCM answers, consumed one per request; the last one repeats */
    private array $answers = [];

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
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
        $this->answers = [static fn () => Http::response(['name' => 'projects/proj-1/messages/0:1'], 200)];
        Http::fake([self::FCM => function () {
            $answer = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];

            return $answer();
        }]);

        $this->member = User::factory()->create();
        $this->member->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);
    }

    public function test_a_2xx_answer_marks_the_delivery_accepted_and_never_delivered(): void
    {
        $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $delivery = $this->delivery('new_message', 'Secret message text from a friend');

        $this->push($delivery);

        $delivery->refresh();
        $this->assertSame(NotificationDelivery::PUSH_ACCEPTED, $delivery->push_status);
        $this->assertSame(1, $delivery->devices_targeted);
        $this->assertSame(1, $delivery->devices_accepted);
        $this->assertSame(0, $delivery->devices_failed);
        $this->assertNotNull($delivery->accepted_at);
        $this->assertNull($delivery->opened_at);
        $this->assertNotContains($delivery->push_status, ['delivered']);
        $this->assertCount(1, $this->sent());
    }

    public function test_the_push_payload_is_data_only_generic_and_carries_no_private_data(): void
    {
        $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $delivery = $this->delivery('purchase_success', 'Order order_Pay123 added 500 coins for INR 499.00', ['purchase_id' => 77, 'coins' => 500, 'link' => '/wallet']);

        $this->push($delivery);

        $message = $this->sent()[0];
        $this->assertArrayNotHasKey('notification', $message);
        $this->assertSame('notif', $message['data']['kind']);
        $this->assertSame('Purchase successful', $message['data']['t']);
        $this->assertSame('Your wallet was updated', $message['data']['b']);
        $this->assertSame('/wallet', $message['data']['link']);
        $this->assertSame('luvzy_account', $message['data']['ch']);
        $this->assertSame((string) $delivery->id, $message['data']['did']);
        $this->assertSame('HIGH', $message['android']['priority']);
        $json = json_encode($message, JSON_THROW_ON_ERROR);
        foreach (['order_Pay123', '500', '499', 'purchase_id', 'coins', 'INR'] as $private) {
            $this->assertStringNotContainsString($private, $json, $private);
        }
        foreach ($message['data'] as $value) {
            $this->assertIsString($value);
        }
    }

    public function test_new_message_push_is_fully_generic_without_sender_or_body(): void
    {
        $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $delivery = $this->delivery('new_message', 'Meera: see you at 9, my number is 9876543210', ['conversation_id' => 5, 'actor_id' => 9, 'link' => '/chats/5']);

        $this->push($delivery);

        $data = $this->sent()[0]['data'];
        $this->assertSame('You have a new message', $data['b']);
        $this->assertSame('/chats/5', $data['link']);
        $this->assertSame('luvzy_messages', $data['ch']);
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Meera', $json);
        $this->assertStringNotContainsString('9876543210', $json);
    }

    public function test_unknown_links_and_non_https_images_are_dropped(): void
    {
        $this->assertSame('/home', NotificationPushPayload::safeLink('/home'));
        $this->assertSame('/chats/12', NotificationPushPayload::safeLink('/chats/12'));
        $this->assertSame('/profile/3', NotificationPushPayload::safeLink('/profile/3'));
        foreach (['https://evil.test/x', '/admin', '/chats/abc', 'javascript:alert(1)', '/home?x=1', '//evil.test'] as $bad) {
            $this->assertNull(NotificationPushPayload::safeLink($bad), $bad);
        }
        $this->assertSame('https://cdn.example.test/a.jpg', NotificationPushPayload::safeImage('https://cdn.example.test/a.jpg'));
        $this->assertNull(NotificationPushPayload::safeImage('http://cdn.example.test/a.jpg'));
        $this->assertNull(NotificationPushPayload::safeImage('javascript:alert(1)'));
    }

    public function test_campaign_deliveries_push_the_campaign_copy_on_the_offers_channel_with_normal_priority(): void
    {
        $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $delivery = $this->delivery('special_discount', 'Flat 20 percent off this weekend', ['link' => '/wallet', 'image_url' => 'https://cdn.example.test/offer.jpg'], 'Weekend offer', NotificationDelivery::SOURCE_CAMPAIGN);

        $this->push($delivery);

        $message = $this->sent()[0];
        $this->assertSame('Weekend offer', $message['data']['t']);
        $this->assertSame('Flat 20 percent off this weekend', $message['data']['b']);
        $this->assertSame('https://cdn.example.test/offer.jpg', $message['data']['img']);
        $this->assertSame('luvzy_offers', $message['data']['ch']);
        $this->assertSame('NORMAL', $message['android']['priority']);
    }

    public function test_queues_keep_campaign_pushes_away_from_automatic_ones(): void
    {
        $this->assertSame('default', (new SendNotificationPush([1]))->queue);
        $this->assertSame('push-bulk', (new SendNotificationPush([1], NotificationDelivery::SOURCE_CAMPAIGN))->queue);
        $this->assertSame(3, SendNotificationPush::MAX_ROUNDS);
    }

    public function test_unregistered_devices_are_deleted_and_the_delivery_fails_with_the_code_only(): void
    {
        $dead = $this->device('fid_DEADDEADDEADDEADDEAD');
        $this->answers = [static fn () => Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)];
        $delivery = $this->delivery('missed_call', 'x');

        $this->push($delivery);

        $this->assertDatabaseMissing('push_devices', ['id' => $dead->id]);
        $delivery->refresh();
        $this->assertSame(NotificationDelivery::PUSH_FAILED, $delivery->push_status);
        $this->assertSame('UNREGISTERED', $delivery->fcm_error);
        $this->assertSame(1, $delivery->devices_failed);
        $this->assertNotNull($delivery->failed_at);
    }

    public function test_invalid_argument_token_error_deletes_the_device(): void
    {
        $bad = $this->device('fid_BADBADBADBADBADBADBA');
        $this->answers = [static fn () => Http::response(['error' => [
            'status' => 'INVALID_ARGUMENT',
            'message' => 'The registration token is not a valid FCM registration token',
            'details' => [['fieldViolations' => [['field' => 'message.token']]]],
        ]], 400)];
        $delivery = $this->delivery('missed_call', 'x');

        $this->push($delivery);

        $this->assertDatabaseMissing('push_devices', ['id' => $bad->id]);
        $this->assertSame(NotificationDelivery::PUSH_FAILED, $delivery->fresh()->push_status);
    }

    public function test_a_permanent_failure_keeps_the_device_and_does_not_retry(): void
    {
        Queue::fake();
        $device = $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $this->answers = [static fn () => Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403)];
        $delivery = $this->delivery('missed_call', 'x');

        $this->push($delivery);

        $this->assertDatabaseHas('push_devices', ['id' => $device->id]);
        $this->assertSame(NotificationDelivery::PUSH_FAILED, $delivery->fresh()->push_status);
        Queue::assertNothingPushed();
    }

    public function test_only_the_failed_devices_are_retried_and_accepted_ones_are_not_pushed_twice(): void
    {
        Queue::fake();
        $ok = $this->device('fid_OKOKOKOKOKOKOKOKOKOKOK');
        $flaky = $this->device('fid_FLAKYFLAKYFLAKYFLAKY');
        $this->answers = [
            static fn () => Http::response(['name' => 'ok'], 200),
            static fn () => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503),
        ];
        $delivery = $this->delivery('missed_call', 'x');

        $this->push($delivery);

        $delivery->refresh();
        $this->assertSame(NotificationDelivery::PUSH_ACCEPTED, $delivery->push_status);
        $this->assertSame(2, $delivery->devices_targeted);
        $this->assertSame(1, $delivery->devices_accepted);
        $this->assertSame(0, $delivery->devices_failed, 'the retryable device is not failed yet');
        Queue::assertPushed(SendNotificationPush::class, fn (SendNotificationPush $job): bool => $job->deviceIds === [$flaky->id] && $job->round === 2 && $job->deliveryIds === [$delivery->id]);
        Queue::assertPushed(SendNotificationPush::class, 1);
        $this->assertNotSame($ok->id, $flaky->id);
    }

    public function test_a_retryable_failure_stays_sending_until_the_last_round_then_fails(): void
    {
        Queue::fake();
        $device = $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $this->answers = [static fn () => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)];
        $delivery = $this->delivery('missed_call', 'x');

        $this->push($delivery);
        $this->assertSame(NotificationDelivery::PUSH_SENDING, $delivery->fresh()->push_status);

        $this->push($delivery, [$device->id], 2);
        $this->assertSame(NotificationDelivery::PUSH_SENDING, $delivery->fresh()->push_status);

        $this->push($delivery, [$device->id], SendNotificationPush::MAX_ROUNDS);
        $delivery->refresh();
        $this->assertSame(NotificationDelivery::PUSH_FAILED, $delivery->push_status);
        $this->assertSame('UNAVAILABLE', $delivery->fcm_error);
        $this->assertSame(1, $delivery->devices_failed);
        Queue::assertPushed(SendNotificationPush::class, 2);
    }

    public function test_a_second_run_of_the_same_first_round_does_not_push_again(): void
    {
        $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $delivery = $this->delivery('missed_call', 'x');

        $this->push($delivery);
        $this->push($delivery);

        $this->assertCount(1, $this->sent());
    }

    public function test_no_devices_skips_with_no_device(): void
    {
        $delivery = $this->delivery('missed_call', 'x');

        $this->push($delivery);

        $delivery->refresh();
        $this->assertSame(NotificationDelivery::PUSH_SKIPPED, $delivery->push_status);
        $this->assertSame('no_device', $delivery->skip_reason);
        $this->assertCount(0, $this->sent());
    }

    public function test_devices_whose_token_expired_are_not_pushed(): void
    {
        $device = $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $device->token->forceFill(['expires_at' => now()->subMinute()])->save();
        $delivery = $this->delivery('missed_call', 'x');

        $this->push($delivery);

        $this->assertSame('no_device', $delivery->fresh()->skip_reason);
        $this->assertCount(0, $this->sent());
    }

    public function test_fcm_disabled_skips_without_calling_fcm(): void
    {
        config(['services.fcm.enabled' => false]);
        $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $delivery = $this->delivery('missed_call', 'x');

        $this->push($delivery);

        $delivery->refresh();
        $this->assertSame(NotificationDelivery::PUSH_SKIPPED, $delivery->push_status);
        $this->assertSame('fcm_disabled', $delivery->skip_reason);
        Http::assertNothingSent();
    }

    public function test_a_job_that_runs_out_of_attempts_marks_the_queued_delivery_failed(): void
    {
        $delivery = $this->delivery('missed_call', 'x');

        (new SendNotificationPush([$delivery->id]))->failed(new \RuntimeException('boom'));

        $delivery->refresh();
        $this->assertSame(NotificationDelivery::PUSH_FAILED, $delivery->push_status);
        $this->assertSame('job_failed', $delivery->fcm_error);
    }

    public function test_send_with_outcome_reports_the_message_name_and_send_keeps_its_result(): void
    {
        $fcm = app(FcmClient::class);

        $outcome = $fcm->sendWithOutcome(['fid' => 'fid_AAAAAAAAAAAAAAAAAAAAAA', 'data' => ['a' => 'b']]);

        $this->assertSame(FcmResult::Sent, $outcome->result);
        $this->assertSame('projects/proj-1/messages/0:1', $outcome->messageName);
        $this->assertSame(FcmResult::Sent, $fcm->send(['fid' => 'fid_AAAAAAAAAAAAAAAAAAAAAA', 'data' => ['a' => 'b']]));
    }

    /** @param  list<int>  $deviceIds */
    private function push(NotificationDelivery $delivery, array $deviceIds = [], int $round = 1): void
    {
        (new SendNotificationPush([$delivery->id], $delivery->source, $deviceIds, $round))
            ->handle(app(FcmClient::class), app(NotificationPushPayload::class));
    }

    public function test_a_row_another_job_already_claimed_is_not_pushed_again_and_a_queued_row_is_claimed_once(): void
    {
        $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $claimed = $this->delivery('missed_call', 'x');
        $claimed->forceFill(['push_status' => NotificationDelivery::PUSH_SENDING])->save();
        $fresh = $this->delivery('missed_call', 'y');

        $this->push($claimed);
        $this->assertCount(0, $this->sent());
        $this->assertSame(NotificationDelivery::PUSH_SENDING, $claimed->fresh()->push_status);

        $this->push($fresh);
        $this->push($fresh); // a duplicate job
        $this->assertCount(1, $this->sent());
        $this->assertSame(NotificationDelivery::PUSH_ACCEPTED, $fresh->fresh()->push_status);
    }

    public function test_a_crashed_job_leaves_no_row_queued_or_sending(): void
    {
        $queued = $this->delivery('missed_call', 'x');
        $sending = $this->delivery('missed_call', 'y');
        $sending->forceFill(['push_status' => NotificationDelivery::PUSH_SENDING])->save();

        (new SendNotificationPush([$queued->id, $sending->id]))->failed(new \RuntimeException('boom'));

        foreach ([$queued, $sending] as $row) {
            $this->assertSame('failed', $row->fresh()->push_status);
            $this->assertSame('job_failed', $row->fresh()->fcm_error);
        }
    }

    public function test_a_notification_that_expired_before_the_push_ran_is_skipped_not_pushed(): void
    {
        $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $delivery = $this->delivery('special_discount', 'x', source: NotificationDelivery::SOURCE_CAMPAIGN);
        UserNotification::query()->whereKey($delivery->user_notification_id)->update(['expires_at' => now()->subMinute()]);

        $this->push($delivery);

        $this->assertCount(0, $this->sent());
        $delivery->refresh();
        $this->assertSame(NotificationDelivery::PUSH_SKIPPED, $delivery->push_status);
        $this->assertSame('expired', $delivery->skip_reason);
    }

    public function test_the_sweep_fails_pushes_stuck_for_over_an_hour_and_leaves_recent_ones(): void
    {
        $old = $this->delivery('missed_call', 'x');
        NotificationDelivery::query()->whereKey($old->id)->update(['queued_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
        $oldSending = $this->delivery('missed_call', 'y');
        NotificationDelivery::query()->whereKey($oldSending->id)->update(['push_status' => 'sending', 'queued_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
        $recent = $this->delivery('missed_call', 'z');

        $this->artisan('notifications:sweep-stale-pushes')->expectsOutputToContain('Marked 2 stale pushes')->assertSuccessful();

        foreach ([$old, $oldSending] as $row) {
            $this->assertSame('failed', $row->fresh()->push_status);
            $this->assertSame('stale', $row->fresh()->fcm_error);
        }
        $this->assertSame('queued', $recent->fresh()->push_status);
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'notifications:sweep-stale-pushes'));
        $this->assertNotNull($event);
    }

    public function test_a_row_with_a_retry_round_pending_is_not_claimed_and_pushed_again(): void
    {
        Queue::fake();
        $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $this->answers = [static fn () => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)];
        $delivery = $this->delivery('missed_call', 'x', [], 'T', NotificationDelivery::SOURCE_CAMPAIGN);

        $this->push($delivery);
        $this->assertSame(NotificationDelivery::PUSH_SENDING, $delivery->fresh()->push_status);
        $requests = count($this->sent());

        // A recovery re-dispatch (first round) finds nothing to claim while the retry round is pending.
        $this->push($delivery);
        $this->assertCount($requests, $this->sent());
    }

    public function test_the_sweep_redispatches_a_lost_campaign_push_once_and_fails_it_after_a_second_stale_period(): void
    {
        Queue::fake();
        $lost = $this->delivery('promo', 'x', [], 'T', NotificationDelivery::SOURCE_CAMPAIGN);
        $old = now()->subHours(2);
        NotificationDelivery::query()->whereKey($lost->id)->update(['queued_at' => $old, 'created_at' => $old, 'updated_at' => $old]);

        $this->artisan('notifications:sweep-stale-pushes')->expectsOutputToContain('Re-dispatched 1')->expectsOutputToContain('Marked 0 stale')->assertSuccessful();
        Queue::assertPushed(SendNotificationPush::class, fn (SendNotificationPush $job): bool => $job->deliveryIds === [$lost->id] && $job->source === 'campaign');
        $this->assertSame('queued', $lost->fresh()->push_status);

        // Still stuck after another stale period: no third dispatch, the row is failed.
        NotificationDelivery::query()->whereKey($lost->id)->update(['created_at' => now()->subHours(5), 'queued_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
        $this->artisan('notifications:sweep-stale-pushes')->expectsOutputToContain('Re-dispatched 0')->expectsOutputToContain('Marked 1 stale')->assertSuccessful();
        Queue::assertPushed(SendNotificationPush::class, 1);
        $this->assertSame('failed', $lost->fresh()->push_status);
        $this->assertSame('stale', $lost->fresh()->fcm_error);
    }

    public function test_a_job_out_of_time_hands_the_untouched_rows_to_a_fresh_job(): void
    {
        Queue::fake();
        $this->device('fid_AAAAAAAAAAAAAAAAAAAAAA');
        $first = $this->delivery('promo', 'x', [], 'T', NotificationDelivery::SOURCE_CAMPAIGN);
        $second = $this->delivery('promo', 'y', [], 'T', NotificationDelivery::SOURCE_CAMPAIGN);

        (new SendNotificationPush([$first->id, $second->id], 'campaign'))->withBudget(-1)
            ->handle(app(FcmClient::class), app(NotificationPushPayload::class));

        $this->assertSame('accepted', $first->fresh()->push_status);
        $this->assertSame('queued', $second->fresh()->push_status);
        Queue::assertPushed(SendNotificationPush::class, fn (SendNotificationPush $job): bool => $job->deliveryIds === [$second->id] && $job->round === 1);
    }

    public function test_a_deep_link_with_a_trailing_newline_is_rejected(): void
    {
        $this->assertSame('/chats/12', NotificationPushPayload::safeLink('/chats/12'));
        $this->assertNull(NotificationPushPayload::safeLink("/wallet\n"));
        $this->assertNull(NotificationPushPayload::safeLink("/chats/12\n"));
        $this->assertNull(NotificationPushPayload::safeImage("https://example.com/a.png\n"));
    }

    /** @param  array<string, scalar|null>  $data */
    private function delivery(string $key, string $message, array $data = [], string $title = 'Stored title', string $source = NotificationDelivery::SOURCE_AUTOMATIC): NotificationDelivery
    {
        $notification = UserNotification::query()->create([
            'user_id' => $this->member->id, 'title' => $title, 'message' => $message, 'type' => 'test', 'data' => $data === [] ? null : $data,
        ]);

        return NotificationDelivery::query()->create([
            'user_id' => $this->member->id, 'user_notification_id' => $notification->id, 'template_key' => $key, 'source' => $source,
            'in_app_status' => 'stored', 'push_status' => 'queued', 'queued_at' => now(),
        ]);
    }

    private function device(string $fid): PushDevice
    {
        $token = $this->member->createToken('app')->accessToken;

        return PushDevice::query()->create([
            'user_id' => $this->member->id, 'personal_access_token_id' => $token->id, 'fid' => $fid, 'platform' => 'android', 'last_seen_at' => now(),
        ])->load('token');
    }

    /** @return list<array<string,mixed>> the `message` objects sent so far */
    private function sent(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->url() === self::FCM)
            ->map(fn (array $pair): array => $pair[0]->data()['message'])->values()->all();
    }
}
