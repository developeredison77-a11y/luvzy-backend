<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostCallPlan;
use App\Models\NotificationDelivery;
use App\Models\User;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class NotificationsInboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_notification_has_a_tab_and_the_inbox_filters_and_counts_by_tab(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera');
        $this->notification($boy, 'member_online', ['member_id' => $girl->id], 'Meera is online now');
        $this->notification($boy, 'profile.like', ['actor_id' => $girl->id], 'New like');
        $this->notification($boy, 'chat.message', ['conversation_id' => 1, 'actor_id' => $girl->id], 'New message from Meera');
        $this->notification($boy, 'call.missed', ['call_id' => 1, 'caller_id' => $girl->id, 'call_type' => 'audio'], 'Missed audio call');
        $this->notification($boy, 'wallet.coins_added', ['coins' => 100], 'Coins added');
        $this->notification($boy, null, null, 'Welcome to LUVZY!');

        $all = $this->actingAs($boy)->getJson('/api/v1/notifications')->assertOk();
        $all->assertJsonPath('meta.counts', ['all' => 6, 'matches' => 2, 'chats' => 1, 'calls' => 1, 'system' => 2]);
        $this->assertSame(['system', 'system', 'calls', 'chats', 'matches', 'matches'], array_column($all->json('data'), 'category'));

        $this->getJson('/api/v1/notifications?category=matches')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.title', 'New like')
            ->assertJsonPath('meta.counts.all', 6);
        $this->getJson('/api/v1/notifications?category=system')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/notifications?category=calls')->assertOk()->assertJsonPath('data.0.data.call_type', 'audio');
        $this->getJson('/api/v1/notifications?category=nope')->assertUnprocessable();
    }

    public function test_the_person_card_is_given_only_when_the_viewer_may_open_that_profile(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $boy = $this->member('boy', 'Arjun');
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $girl = $this->member('girl', 'Meera', ['is_paid_host' => true, 'host_call_plan_id' => $plan->id]);
        $blocked = $this->member('girl', 'Blocked Girl');
        $unverified = $this->member('girl', 'Unverified Girl', ['is_verified' => false]);
        DB::table('user_interactions')->insert(['user_id' => $blocked->id, 'target_user_id' => $boy->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()]);
        $this->notification($boy, 'member_online', ['member_id' => $girl->id], 'Meera is online now');
        $this->notification($boy, 'member_online', ['member_id' => $blocked->id], 'Blocked is online now');
        $this->notification($boy, 'profile.like', ['actor_id' => $unverified->id], 'New like');

        $data = collect($this->actingAs($boy)->getJson('/api/v1/notifications')->assertOk()->json('data'))->keyBy('title');

        $card = $data['Meera is online now']['person'];
        $this->assertSame($girl->id, $card['id']);
        $this->assertSame('Meera', $card['name']);
        $this->assertTrue($card['online']);
        $this->assertSame(['video', 'audio', 'chat'], $card['available_actions']);
        $this->assertSame(40, $card['video_coins_per_minute']);
        $this->assertNull($data['Blocked is online now']['person']);
        $this->assertNull($data['New like']['person']);
    }

    public function test_a_chat_message_notifies_the_recipient_with_generic_text_and_never_the_body(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $boy = $this->member('boy', 'Arjun');
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $girl = $this->member('girl', 'Meera', ['host_call_plan_id' => $plan->id]);

        $conversation = (int) $this->actingAs($girl)->postJson('/api/v1/chat/conversations', ['participant_id' => $boy->id])->assertOk()->json('data.id');
        $this->actingAs($girl)->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hi Arjun', 'idempotency_key' => 'inbox-test-key-m1'])->assertCreated();

        $this->assertSame(1, DB::table('chat_messages')->where('conversation_id', $conversation)->count());
        $row = DB::table('user_notifications')->where('user_id', $boy->id)->sole();
        $this->assertSame('You have a new message.', $row->message);
        $this->assertStringNotContainsString('Hi Arjun', json_encode($row, JSON_THROW_ON_ERROR));
    }

    public function test_the_migration_turns_notifications_on_for_existing_members_and_by_default(): void
    {
        $member = $this->member('boy', 'Muted Before');
        DB::table('user_profiles')->where('user_id', $member->id)->update(['notifications_enabled' => false]);

        (require database_path('migrations/2026_11_21_000001_turn_on_member_notifications_by_default.php'))->up();

        $this->assertTrue((bool) DB::table('user_profiles')->where('user_id', $member->id)->value('notifications_enabled'));
        $fresh = User::factory()->create();
        DB::table('user_profiles')->insert(['user_id' => $fresh->id, 'account_type' => 'girl', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue((bool) DB::table('user_profiles')->where('user_id', $fresh->id)->value('notifications_enabled'));
    }

    /** @param array<string, mixed> $extra */
    public function test_the_inbox_gives_the_image_link_template_key_and_expiry_and_hides_expired_notifications(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $this->stored($boy, 'Offer with image', ['image_url' => 'https://cdn.example/notification-images/a.png', 'link' => '/wallet'], ['template_key' => 'special_discount', 'expires_at' => now()->addDay()]);
        $this->stored($boy, 'Unsafe link', ['link' => 'https://evil.example/phish', 'image_url' => 'https://cdn.example/b.png']);
        $this->stored($boy, 'Expired offer', ['link' => '/wallet'], ['expires_at' => now()->subMinute()]);

        $response = $this->actingAs($boy)->getJson('/api/v1/notifications')->assertOk();
        $data = collect($response->json('data'))->keyBy('title');

        $this->assertSame(['Unsafe link', 'Offer with image'], array_column($response->json('data'), 'title'));
        $this->assertSame('https://cdn.example/notification-images/a.png', $data['Offer with image']['image']);
        $this->assertSame('/wallet', $data['Offer with image']['link']);
        $this->assertSame('special_discount', $data['Offer with image']['template_key']);
        $this->assertNotNull($data['Offer with image']['expires_at']);
        $this->assertNull($data['Unsafe link']['link']);
        $this->assertNull($data['Unsafe link']['template_key']);
        $this->assertNull($data['Unsafe link']['expires_at']);
        $response->assertJsonPath('meta.counts.all', 2)->assertJsonPath('meta.counts.system', 2)->assertJsonPath('meta.unread_count', 2);
    }

    public function test_engagement_sets_opened_and_clicked_once_and_only_for_the_owner(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $other = $this->member('girl', 'Meera');
        $id = $this->stored($boy, 'Offer', ['link' => '/wallet']);
        $delivery = NotificationDelivery::query()->create([
            'user_id' => $boy->id, 'user_notification_id' => $id, 'source' => 'campaign', 'in_app_status' => 'stored', 'push_status' => 'accepted',
        ]);

        $this->actingAs($other)->postJson("/api/v1/notifications/$id/engagement", ['event' => 'opened'])->assertNotFound();
        $this->assertNull($delivery->fresh()->opened_at);

        $this->actingAs($boy)->postJson("/api/v1/notifications/$id/engagement", ['event' => 'opened', 'source' => 'push'])
            ->assertOk()->assertJsonPath('data.recorded', true)->assertJsonPath('data.event', 'opened');
        $openedAt = $delivery->fresh()->opened_at;
        $this->assertNotNull($openedAt);
        $this->assertNull($delivery->fresh()->clicked_at);

        $this->travel(5)->minutes();
        $this->postJson("/api/v1/notifications/$id/engagement", ['event' => 'opened', 'source' => 'inbox'])->assertOk()->assertJsonPath('data.recorded', false);
        $this->assertEquals($openedAt, $delivery->fresh()->opened_at);

        $this->postJson("/api/v1/notifications/$id/engagement", ['event' => 'clicked', 'source' => 'inbox'])->assertOk()->assertJsonPath('data.recorded', true);
        $clickedAt = $delivery->fresh()->clicked_at;
        $this->assertNotNull($clickedAt);
        $this->travel(5)->minutes();
        $this->postJson("/api/v1/notifications/$id/engagement", ['event' => 'clicked'])->assertOk()->assertJsonPath('data.recorded', false);
        $this->assertEquals($clickedAt, $delivery->fresh()->clicked_at);

        $this->postJson("/api/v1/notifications/$id/engagement", ['event' => 'delivered'])->assertStatus(422)->assertJsonValidationErrors('event');
        $this->postJson("/api/v1/notifications/$id/engagement", ['event' => 'opened', 'source' => 'email'])->assertStatus(422)->assertJsonValidationErrors('source');
        $this->postJson("/api/v1/notifications/$id/engagement", [])->assertStatus(422);
        $this->postJson('/api/v1/notifications/999999/engagement', ['event' => 'opened'])->assertNotFound();
    }

    public function test_engagement_on_a_notification_without_a_delivery_row_is_accepted_and_records_nothing(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $id = $this->stored($boy, 'Old notification');

        $this->actingAs($boy)->postJson("/api/v1/notifications/$id/engagement", ['event' => 'clicked'])
            ->assertOk()->assertJsonPath('data.recorded', false);
        $this->assertSame(0, NotificationDelivery::query()->count());
    }

    public function test_engagement_works_on_the_mobile_surface_and_needs_a_signed_in_member(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $id = $this->stored($boy, 'Offer');
        NotificationDelivery::query()->create(['user_id' => $boy->id, 'user_notification_id' => $id, 'source' => 'campaign', 'in_app_status' => 'stored', 'push_status' => 'queued']);

        $this->postJson("/api/mobile/v1/notifications/$id/engagement", ['event' => 'opened'])->assertUnauthorized();
        $token = $boy->createToken('app')->plainTextToken;
        $this->withToken($token)->postJson("/api/mobile/v1/notifications/$id/engagement", ['event' => 'opened'])->assertOk()->assertJsonPath('data.recorded', true);
        $this->assertNotNull(NotificationDelivery::query()->firstOrFail()->opened_at);
    }

    public function test_the_offers_preference_never_changes_the_in_app_switch(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $boy->profile->forceFill(['notifications_enabled' => true, 'promotional_notifications_enabled' => true])->save();

        $this->actingAs($boy)->getJson('/api/v1/notification-preferences')->assertOk()
            ->assertExactJson(['notifications_enabled' => true, 'promotional_notifications_enabled' => true]);

        $this->patchJson('/api/v1/notification-preferences', ['promotional_notifications_enabled' => false])->assertOk()
            ->assertJson(['notifications_enabled' => true, 'promotional_notifications_enabled' => false]);
        $profile = $boy->profile()->first();
        $this->assertTrue((bool) $profile->notifications_enabled);
        $this->assertFalse((bool) $profile->promotional_notifications_enabled);

        // The all-notifications switch keeps working on its own and leaves the offers switch as it was.
        $this->patchJson('/api/v1/notification-preferences', ['notifications_enabled' => false])->assertOk()
            ->assertJson(['notifications_enabled' => false, 'promotional_notifications_enabled' => false]);
        $this->patchJson('/api/v1/notification-preferences', ['promotional_notifications_enabled' => true, 'notifications_enabled' => true])->assertOk()
            ->assertJson(['notifications_enabled' => true, 'promotional_notifications_enabled' => true]);

        $this->patchJson('/api/v1/notification-preferences', [])->assertStatus(422);
        $this->patchJson('/api/v1/notification-preferences', ['promotional_notifications_enabled' => 'maybe'])->assertStatus(422);
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @param  array<string, mixed>  $extra
     */
    private function stored(User $user, string $title, ?array $data = null, array $extra = []): int
    {
        static $minute = 0;
        $at = now()->subHour()->addMinutes(++$minute);

        return (int) DB::table('user_notifications')->insertGetId([
            'user_id' => $user->id, 'title' => $title, 'message' => 'Message', 'type' => null,
            'data' => $data === null ? null : json_encode($data), 'created_at' => $at, 'updated_at' => $at,
        ] + $extra);
    }

    private function member(string $type, string $name, array $extra = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'chat_enabled' => true, ...$extra])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }

    private function notification(User $user, ?string $type, ?array $data, string $title): void
    {
        static $minute = 0;
        $at = now()->subHour()->addMinutes(++$minute);
        DB::table('user_notifications')->insert([
            'user_id' => $user->id, 'title' => $title, 'message' => 'Message', 'type' => $type,
            'data' => $data === null ? null : json_encode($data), 'created_at' => $at, 'updated_at' => $at,
        ]);
    }
}
