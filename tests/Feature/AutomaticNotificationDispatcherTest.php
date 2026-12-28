<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendNotificationPush;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserNotificationOverride;
use App\Services\Notifications\AutomaticNotificationDispatcher;
use App\Services\Notifications\AutomaticNotificationPolicy;
use App\Services\Notifications\NotificationTemplateRenderer;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class AutomaticNotificationDispatcherTest extends TestCase
{
    use RefreshDatabase;

    private AutomaticNotificationDispatcher $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(NotificationTemplateSeeder::class);
        config(['services.fcm.enabled' => true]);
        Queue::fake();
        $this->dispatcher = app(AutomaticNotificationDispatcher::class);
    }

    public function test_an_allowed_event_stores_the_inbox_row_records_a_queued_delivery_and_queues_the_push_after_commit(): void
    {
        $girl = $this->member('girl');
        $this->device($girl);

        $delivery = $this->dispatcher->send('missed_call', $girl, [], ['call_id' => 4, 'link' => '/calls'], 'call:4:missed');

        $row = UserNotification::query()->where('user_id', $girl->id)->firstOrFail();
        $this->assertSame('Missed call', $row->title);
        $this->assertSame('You missed a call. Someone tried to reach you.', $row->message);
        $this->assertSame('call.missed', $row->type);
        $this->assertSame('missed_call', $row->template_key);
        $this->assertSame('call:4:missed', $row->dedupe_key);
        $this->assertSame(4, $row->data['call_id']);
        $this->assertSame('/calls', $row->data['link']);
        $this->assertSame(NotificationDelivery::SOURCE_AUTOMATIC, $delivery->source);
        $this->assertSame('stored', $delivery->in_app_status);
        $this->assertSame('queued', $delivery->push_status);
        $this->assertSame($row->id, $delivery->user_notification_id);
        $this->assertNotNull($delivery->queued_at);
        Queue::assertPushed(SendNotificationPush::class, fn (SendNotificationPush $job): bool => $job->deliveryIds === [$delivery->id] && $job->queue === 'default');
    }

    public function test_the_template_deep_link_is_used_when_the_caller_gives_none(): void
    {
        $boy = $this->member('boy');

        $this->dispatcher->send('purchase_success', $boy, [], ['purchase_id' => 9], 'coin-purchase:9:paid');

        $this->assertSame('/wallet', UserNotification::query()->where('user_id', $boy->id)->firstOrFail()->data['link']);
    }

    public function test_denied_notifications_write_a_skipped_delivery_with_the_reason_and_no_inbox_row_or_push(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $this->device($boy);

        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();
        $this->assertSkipped($this->dispatcher->send('new_message', $boy), 'master_off');
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => true, 'girls_enabled' => false])->save();

        $this->assertSkipped($this->dispatcher->send('new_message', $girl), 'audience_off');
        NotificationTemplate::query()->where('key', 'new_message')->update(['enabled' => false]);
        AutomaticNotificationPolicy::flush();
        $this->assertSkipped($this->dispatcher->send('new_message', $boy), 'type_off');
        NotificationTemplate::query()->where('key', 'new_message')->update(['enabled' => true]);
        AutomaticNotificationPolicy::flush();
        UserNotificationOverride::query()->create(['user_id' => $boy->id, 'template_key' => 'new_message', 'enabled' => false]);
        $this->assertSkipped($this->dispatcher->send('new_message', $boy), 'user_override');
        $boy->profile->forceFill(['notifications_enabled' => false])->save();
        UserNotificationOverride::query()->delete();
        $this->assertSkipped($this->dispatcher->send('new_message', $boy), 'user_opted_out');

        $this->assertSame(0, UserNotification::query()->count());
        Queue::assertNotPushed(SendNotificationPush::class);
    }

    public function test_a_repeat_of_the_same_event_is_recorded_once_as_duplicate_and_not_pushed_twice(): void
    {
        $girl = $this->member('girl');
        $this->device($girl);

        $first = $this->dispatcher->send('missed_call', $girl, [], [], 'call:7:missed');
        $second = $this->dispatcher->send('missed_call', $girl, [], [], 'call:7:missed');

        $this->assertSame('queued', $first->push_status);
        $this->assertSkipped($second, 'duplicate');
        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->count());
        Queue::assertPushed(SendNotificationPush::class, 1);
    }

    public function test_blocks_and_self_actions_are_skipped_as_blocked(): void
    {
        $sender = $this->member('boy');
        $recipient = $this->member('girl');
        DB::table('user_interactions')->insert(['user_id' => $recipient->id, 'target_user_id' => $sender->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSkipped($this->dispatcher->send('new_message', $recipient, [], [], 'chat:1', $sender), 'blocked');
        $this->assertSame(0, UserNotification::query()->count());
    }

    public function test_push_is_recorded_as_skipped_when_fcm_is_off_or_the_member_has_no_device(): void
    {
        $girl = $this->member('girl');

        $noDevice = $this->dispatcher->send('missed_call', $girl, [], [], 'call:1:missed');
        $this->assertSame('stored', $noDevice->in_app_status);
        $this->assertSame('skipped', $noDevice->push_status);
        $this->assertSame('no_device', $noDevice->skip_reason);

        $this->device($girl);
        config(['services.fcm.enabled' => false]);
        $off = $this->dispatcher->send('missed_call', $girl, [], [], 'call:2:missed');
        $this->assertSame('fcm_disabled', $off->skip_reason);
        $this->assertSame(2, UserNotification::query()->where('user_id', $girl->id)->count(), 'the inbox row is still stored');
        Queue::assertNotPushed(SendNotificationPush::class);
    }

    public function test_it_never_throws_into_the_caller(): void
    {
        $girl = $this->member('girl');
        Schema::drop('notification_deliveries'); // the recorder fails after the inbox row is written

        $result = $this->dispatcher->send('missed_call', $girl);

        $this->assertNull($result);
    }

    public function test_incoming_call_and_campaign_keys_are_not_sent_through_the_dispatcher(): void
    {
        $girl = $this->member('girl');

        $this->assertNull($this->dispatcher->send('incoming_call', $girl));
        $this->assertNull($this->dispatcher->send('welcome', $girl));
        $this->assertSame(0, UserNotification::query()->count());
        $this->assertSame(0, NotificationDelivery::query()->count());
    }

    public function test_renderer_uses_boy_and_girl_variants_and_fills_placeholders(): void
    {
        $renderer = app(NotificationTemplateRenderer::class);
        $template = new NotificationTemplate([
            'title' => 'Hello {name}', 'message' => 'Base for {name}', 'title_girls' => 'Host update', 'message_girls' => 'Hi host {name}, {missing} ok',
        ]);

        $this->assertSame(['title' => 'Hello Asha', 'message' => 'Base for Asha'], $renderer->render($template, 'boy', ['name' => 'Asha']));
        $this->assertSame(['title' => 'Host update', 'message' => 'Hi host Asha, ok'], $renderer->render($template, 'girl', ['name' => 'Asha']));
        $this->assertSame('Hello Asha', $renderer->render(new NotificationTemplate(['title' => 'Hello {name}', 'message' => 'x']), null, ['name' => '<b>Asha</b>'])['title'], 'tags in values are stripped');
    }

    public function test_renderer_falls_back_to_lang_keys_then_the_catalog_when_the_template_text_is_blank(): void
    {
        $renderer = app(NotificationTemplateRenderer::class);
        $blank = new NotificationTemplate(['title' => '', 'message' => '']);

        $fromLang = $renderer->render($blank, 'girl', ['coins' => 120], ['title' => 'notifications.coins_added.title', 'message' => 'notifications.coins_added.message'], 'purchase_success');
        $this->assertSame('Coins added', $fromLang['title']);
        $this->assertSame('120 coins were added to your wallet.', $fromLang['message']);

        $fromCatalog = $renderer->render(null, 'girl', ['coins' => 120], [], 'purchase_success');
        $this->assertSame('Purchase successful', $fromCatalog['title']);
        $this->assertSame('120 coins successfully added to your wallet.', $fromCatalog['message']);
    }

    public function test_a_girl_variant_on_the_stored_template_reaches_the_inbox(): void
    {
        NotificationTemplate::query()->where('key', 'withdrawal_update')->update(['title_girls' => 'Payout news', 'message_girls' => 'Your payout moved on.']);
        $girl = $this->member('girl');

        $this->dispatcher->send('withdrawal_update', $girl, [], ['withdrawal_id' => 3], 'withdrawal:3:approved');

        $row = UserNotification::query()->where('user_id', $girl->id)->firstOrFail();
        $this->assertSame('Payout news', $row->title);
        $this->assertSame('Your payout moved on.', $row->message);
    }

    private function assertSkipped(?NotificationDelivery $delivery, string $reason): void
    {
        $this->assertNotNull($delivery);
        $this->assertSame('skipped', $delivery->in_app_status);
        $this->assertSame('skipped', $delivery->push_status);
        $this->assertSame($reason, $delivery->skip_reason);
        $this->assertNull($delivery->user_notification_id);
    }

    public function test_a_failed_push_dispatch_marks_the_delivery_failed_instead_of_leaving_it_queued(): void
    {
        $girl = $this->member('girl');
        $this->device($girl);
        $this->instance(Dispatcher::class, Mockery::mock(Dispatcher::class, function ($mock): void {
            $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('queue unavailable'));
        })->shouldIgnoreMissing());

        $delivery = $this->dispatcher->send('missed_call', $girl, [], ['call_id' => 9], 'call:9:missed');

        $this->assertNotNull($delivery);
        $row = $delivery->fresh();
        $this->assertSame('failed', $row->push_status);
        $this->assertSame('dispatch_failed', $row->fcm_error);
        $this->assertNotNull($row->failed_at);
    }

    private function device(User $user): PushDevice
    {
        $token = $user->createToken('app')->accessToken;

        return PushDevice::query()->create([
            'user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_pad((string) $user->id, 20, 'A'), 'platform' => 'android', 'last_seen_at' => now(),
        ]);
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user->fresh(['profile']);
    }
}
