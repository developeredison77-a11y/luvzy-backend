<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostCallPlan;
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

    public function test_a_chat_message_notifies_the_recipient_once_per_unread_conversation(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $boy = $this->member('boy', 'Arjun');
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $girl = $this->member('girl', 'Meera', ['host_call_plan_id' => $plan->id]);

        $conversation = (int) $this->actingAs($girl)->postJson('/api/v1/chat/conversations', ['participant_id' => $boy->id])->assertOk()->json('data.id');
        $send = fn (string $key, string $body) => $this->actingAs($girl)->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => $body, 'idempotency_key' => 'inbox-test-key-'.$key])->assertCreated();
        $send('m1', "Hi Arjun,\n how are you?");
        $send('m2', 'Are you there?');
        $send('m1', "Hi Arjun,\n how are you?");

        $rows = DB::table('user_notifications')->where('user_id', $boy->id)->where('type', 'chat.message')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('New message from Meera', $rows[0]->title);
        $this->assertSame('Hi Arjun, how are you?', $rows[0]->message);
        $this->assertSame(['conversation_id' => $conversation, 'actor_id' => $girl->id], json_decode($rows[0]->data, true));
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $girl->id)->count());

        // Once he has read it, the next message notifies again.
        DB::table('user_notifications')->where('user_id', $boy->id)->update(['read_at' => now()]);
        $send('m3', 'Hello again');
        $this->assertSame(2, DB::table('user_notifications')->where('user_id', $boy->id)->where('type', 'chat.message')->count());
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
