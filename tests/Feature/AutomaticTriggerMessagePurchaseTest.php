<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendNotificationPush;
use App\Models\ChatMessage;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\HostCallPlan;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserNotification;
use App\Models\UserNotificationOverride;
use App\Models\WalletAccount;
use App\Services\Notifications\NotificationPushPayload;
use App\Services\Payments\CoinPurchaseService;
use Database\Seeders\HostCallPlanSeeder;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Trigger wiring: New Message (ChatMessagingService::send) and Purchase Success (CoinPurchaseService) through the dispatcher. */
final class AutomaticTriggerMessagePurchaseTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_BODY = 'Meet me at the secret cafe tonight';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([HostCallPlanSeeder::class, NotificationTemplateSeeder::class]);
        config(['services.fcm.enabled' => true]);
        Queue::fake();
    }

    public function test_a_sent_message_writes_a_generic_inbox_row_and_a_delivery_row_for_the_recipient_only(): void
    {
        [$boy, $girl, $conversation] = $this->pair();
        $this->device($girl);

        $this->send($boy, $conversation, 'msg-key-000000001')->assertCreated();

        $row = UserNotification::query()->where('user_id', $girl->id)->sole();
        $this->assertSame('chat.message', $row->type);
        $this->assertSame('new_message', $row->template_key);
        $this->assertSame('chat:'.$conversation, $row->dedupe_key);
        $this->assertSame($conversation, $row->data['conversation_id']);
        $this->assertSame('/chats/'.$conversation, $row->data['link']);
        $this->assertSame($boy->id, $row->data['actor_id'], 'The sender id stays in the inbox row for the sender card.');
        $this->assertStringNotContainsString('secret cafe', json_encode($row->toArray(), JSON_THROW_ON_ERROR));
        $this->assertSame(0, UserNotification::query()->where('user_id', $boy->id)->count());

        $delivery = NotificationDelivery::query()->where('user_id', $girl->id)->sole();
        $this->assertSame('new_message', $delivery->template_key);
        $this->assertSame('stored', $delivery->in_app_status);
        $this->assertSame('queued', $delivery->push_status);
        Queue::assertPushed(SendNotificationPush::class, 1);

        $payload = app(NotificationPushPayload::class)->forDelivery($delivery, $row, true);
        $this->assertStringNotContainsString('secret cafe', json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('actor_id', json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertSame('You have a new message', $payload['data']['b']);
    }

    public function test_an_idempotent_replay_and_a_second_unread_message_notify_only_once(): void
    {
        [$boy, $girl, $conversation] = $this->pair();

        $this->send($boy, $conversation, 'msg-key-000000001')->assertCreated();
        $this->send($boy, $conversation, 'msg-key-000000001')->assertCreated(); // replay of the stored message
        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->count());
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $girl->id)->count());

        $this->send($boy, $conversation, 'msg-key-000000002', 'Another one')->assertCreated(); // still unread: coalesced
        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->count());
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $girl->id)->count(), 'A coalesced message records no delivery row.');
        $this->assertSame(2, ChatMessage::query()->count());
    }

    public function test_a_read_notification_lets_the_next_message_notify_again(): void
    {
        [$boy, $girl, $conversation] = $this->pair();

        $this->send($boy, $conversation, 'msg-key-000000001')->assertCreated();
        UserNotification::query()->where('user_id', $girl->id)->update(['read_at' => now()]);
        $this->send($boy, $conversation, 'msg-key-000000002', 'Next')->assertCreated();

        $this->assertSame(2, UserNotification::query()->where('user_id', $girl->id)->count());
    }

    public function test_a_chat_block_stops_the_notification_but_the_dispatcher_never_breaks_sending(): void
    {
        [$boy, $girl, $conversation] = $this->pair();
        UserInteraction::query()->create(['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'block']);

        $response = $this->send($boy, $conversation, 'msg-key-000000001');

        $this->assertSame(0, UserNotification::query()->where('user_id', $girl->id)->count());
        $this->assertNotSame(500, $response->getStatusCode());
    }

    public function test_new_message_is_skipped_with_the_right_reason_for_master_off_type_off_and_audience_off(): void
    {
        [$boy, $girl, $conversation] = $this->pair();

        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();
        $this->send($boy, $conversation, 'msg-key-000000001')->assertCreated();
        $this->assertSkipped($girl, 'new_message', 'master_off');
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => true])->save();

        $this->template('new_message')->update(['enabled' => false]);
        $this->send($boy, $conversation, 'msg-key-000000002', 'Two')->assertCreated();
        $this->assertSkipped($girl, 'new_message', 'type_off');
        $this->template('new_message')->update(['enabled' => true]);

        $this->template('new_message')->update(['girls_enabled' => false]);
        $this->send($boy, $conversation, 'msg-key-000000003', 'Three')->assertCreated();
        $this->assertSkipped($girl, 'new_message', 'audience_off');

        $this->assertSame(0, UserNotification::query()->where('user_id', $girl->id)->count());
        Queue::assertNotPushed(SendNotificationPush::class);
    }

    public function test_a_user_override_disables_one_user_and_an_enabling_override_cannot_beat_master_off(): void
    {
        [$boy, $girl, $conversation] = $this->pair();
        UserNotificationOverride::query()->create(['user_id' => $girl->id, 'template_key' => 'new_message', 'enabled' => false]);

        $this->send($boy, $conversation, 'msg-key-000000001')->assertCreated();
        $this->assertSkipped($girl, 'new_message', 'user_override');

        UserNotificationOverride::query()->where('user_id', $girl->id)->update(['enabled' => true]);
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();
        $this->send($boy, $conversation, 'msg-key-000000002', 'Two')->assertCreated();
        $this->assertSame(0, UserNotification::query()->where('user_id', $girl->id)->count());
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $girl->id)->where('skip_reason', 'master_off')->count());
    }

    public function test_purchase_success_notifies_once_for_repeated_settlement_with_coins_in_the_inbox_but_not_in_the_push(): void
    {
        $buyer = $this->member('boy');
        $this->device($buyer);
        $purchase = $this->purchase($buyer);
        $service = app(CoinPurchaseService::class);

        $service->settle($purchase, 'pay_1');
        $service->settle($purchase, 'pay_1'); // the webhook arriving after the verify call

        $row = UserNotification::query()->where('user_id', $buyer->id)->sole();
        $this->assertSame('wallet.coins_added', $row->type);
        $this->assertSame('purchase_success', $row->template_key);
        $this->assertSame('Purchase successful', $row->title);
        $this->assertSame('110 coins successfully added to your wallet.', $row->message);
        $this->assertSame('coin-purchase:'.$purchase->id.':paid', $row->dedupe_key);

        $delivery = NotificationDelivery::query()->where('user_id', $buyer->id)->sole();
        $this->assertSame('queued', $delivery->push_status);
        $payload = app(NotificationPushPayload::class)->forDelivery($delivery, $row, true);
        $this->assertSame('Your wallet was updated', $payload['data']['b']);
        $this->assertStringNotContainsString('110', json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('order_', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function test_purchase_success_respects_type_off_and_boys_off(): void
    {
        $buyer = $this->member('boy');
        $this->template('purchase_success')->update(['boys_enabled' => false]);
        app(CoinPurchaseService::class)->settle($this->purchase($buyer), 'pay_1');
        $this->assertSkipped($buyer, 'purchase_success', 'audience_off');

        $other = $this->member('boy');
        $this->template('purchase_success')->update(['boys_enabled' => true, 'enabled' => false]);
        app(CoinPurchaseService::class)->settle($this->purchase($other, 'order_2', 'k-0000000000002'), 'pay_2');
        $this->assertSkipped($other, 'purchase_success', 'type_off');
        $this->assertSame(0, UserNotification::query()->count());
    }

    private function assertSkipped(User $user, string $key, string $reason): void
    {
        $this->assertTrue(
            NotificationDelivery::query()->where('user_id', $user->id)->where('template_key', $key)->where('skip_reason', $reason)->where('in_app_status', 'skipped')->where('push_status', 'skipped')->exists(),
            "no skipped delivery with reason {$reason}",
        );
    }

    private function template(string $key): NotificationTemplate
    {
        return NotificationTemplate::query()->where('key', $key)->firstOrFail();
    }

    private function purchase(User $buyer, string $order = 'order_1', string $key = 'k-0000000000001'): CoinPurchase
    {
        $package = CoinPackage::query()->first() ?? CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);

        return CoinPurchase::query()->forceCreate([
            'user_id' => $buyer->id, 'coin_package_id' => $package->id, 'package_name' => 'Starter', 'package_code' => 'STARTER',
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => $key, 'provider' => 'razorpay', 'provider_order_id' => $order, 'status' => 'created',
        ]);
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function pair(): array
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $plan->update(['chat_message_limit' => 12, 'chat_coins_per_package' => 10]);
        $girl->forceFill(['host_call_plan_id' => $plan->id])->save();
        WalletAccount::query()->forceCreate(['user_id' => $boy->id, 'asset_type' => 'coins', 'unit_code' => 'COIN', 'balance_units' => 100, 'is_active' => true]);
        $conversation = (int) $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()->json('data.id');

        return [$boy, $girl->fresh(['hostCallPlan']), $conversation];
    }

    private function send(User $sender, int $conversation, string $key, string $body = self::SECRET_BODY)
    {
        return $this->actingAs($sender)->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => $body, 'idempotency_key' => $key]);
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
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['status' => 'active', 'is_verified' => true, 'chat_enabled' => true]);
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user->fresh(['profile']);
    }
}
