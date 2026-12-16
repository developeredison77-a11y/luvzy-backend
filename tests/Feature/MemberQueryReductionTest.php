<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Locks the response and a query ceiling for the chat detail/messages, notifications inbox and call history endpoints. */
final class MemberQueryReductionTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
    }

    /** @return array{0:int,1:list<string>} */
    private function queries(callable $run): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return [count($sql), $sql];
    }

    public function test_chat_detail_and_messages_keep_their_values_and_use_few_queries(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        Sanctum::actingAs($girl);
        $conversation = (int) $this->postJson('/api/v1/chat/conversations', ['participant_id' => $boy->id])->assertOk()->json('data.id');
        $first = (int) $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'one', 'idempotency_key' => 'reduce-key-000001'])->assertCreated()->json('data.id');
        $second = (int) $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'two', 'idempotency_key' => 'reduce-key-000002'])->assertCreated()->json('data.id');

        $this->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk()
            ->assertJsonPath('data.unread_count', 0)->assertJsonPath('data.read_through_id', null)->assertJsonPath('data.delivered_through_id', null);

        Sanctum::actingAs($boy);
        $this->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk()
            ->assertJsonPath('data.unread_count', 2)->assertJsonPath('data.latest_message.id', $second)
            ->assertJsonPath('data.read_through_id', null)->assertJsonPath('data.delivered_through_id', null);
        $this->patchJson("/api/v1/chat/conversations/{$conversation}/read", ['through_id' => $first])->assertOk();

        Sanctum::actingAs($girl);
        $readAt = (string) DB::table('chat_messages')->where('id', $first)->value('read_at');
        $this->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk()
            ->assertJsonPath('data.read_through_id', $first)->assertJsonPath('data.delivered_through_id', $second)
            ->assertJsonPath('data.read_through_at', Carbon::parse($readAt)->toISOString())
            ->assertJsonPath('data.unread_count', 0);

        Sanctum::actingAs($boy);
        [$detailCount] = $this->queries(fn () => $this->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk());
        $this->assertLessThanOrEqual(18, $detailCount, "chat detail ran {$detailCount} queries");
        [$messagesCount] = $this->queries(fn () => $this->getJson("/api/v1/chat/conversations/{$conversation}/messages")->assertOk()
            ->assertJsonPath('data.0.id', $first)->assertJsonPath('data.1.id', $second)->assertJsonPath('data.1.mine', false));
        $this->assertLessThanOrEqual(9, $messagesCount, "chat messages ran {$messagesCount} queries");

        $this->getJson('/api/v1/chat/conversations')->assertOk()
            ->assertJsonPath('data.0.id', $conversation)->assertJsonPath('data.0.unread_count', 1);
    }

    public function test_notifications_inbox_counts_come_from_one_aggregate(): void
    {
        $boy = $this->boy();
        $rows = [
            ['member_online', null], ['profile.like', now()], ['chat.message', null], ['call.missed', null], ['call.rated', null],
            ['wallet.coins_added', null], [null, null], ['profile.match', null],
        ];
        foreach ($rows as $i => [$type, $read]) {
            DB::table('user_notifications')->insert([
                'user_id' => $boy->id, 'title' => 'T'.$i, 'message' => 'M', 'type' => $type, 'read_at' => $read,
                'expires_at' => $type === 'profile.match' ? now()->subMinute() : null, 'created_at' => now()->subMinutes(10 - $i), 'updated_at' => now(),
            ]);
        }
        $this->assertSame(8, UserNotification::query()->count());

        $this->actingAs($boy);
        $this->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonPath('meta.counts', ['all' => 7, 'matches' => 2, 'chats' => 1, 'calls' => 2, 'system' => 2])
            ->assertJsonPath('meta.unread_count', 6)->assertJsonPath('meta.last_page', 1)->assertJsonCount(7, 'data');
        $this->getJson('/api/v1/notifications?category=calls')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.counts.all', 7);

        [, $sql] = $this->queries(fn () => $this->getJson('/api/v1/notifications')->assertOk());
        $counts = array_filter($sql, fn (string $q): bool => str_contains($q, 'user_notifications') && str_contains(strtolower($q), 'count('));
        $this->assertCount(2, $counts, 'one paginator total plus one aggregate: '.implode(' | ', $counts));
    }

    public function test_call_history_keeps_its_rows_and_asks_about_blocks_once(): void
    {
        $boy = $this->boy(1000);
        $girls = [$this->girl(), $this->girl(), $this->girl()];
        $ids = [];
        foreach ($girls as $i => $girl) {
            $call = $this->answeredCall($boy, $girl, 'video', 'hist-key-'.str_pad((string) $i, 6, '0', STR_PAD_LEFT));
            $this->travel(20)->seconds();
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
            $ids[] = $call->id;
        }
        $this->block($boy, $girls[1]);
        CallSession::query()->findOrFail($ids[2])->forceFill(['caller_hidden_at' => now()])->save();

        $this->actingAs($boy);
        $response = $this->getJson('/api/v1/calls')->assertOk();
        $this->assertSame([$ids[1], $ids[0]], array_column($response->json('data'), 'id'));
        $response->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.rating.can_rate', false)->assertJsonPath('data.1.rating.can_rate', true)
            ->assertJsonPath('data.0.peer.call_options', ['audio' => false, 'video' => false]);

        $this->actingAs($girls[0])->getJson('/api/v1/calls')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $ids[0]);

        [, $sql] = $this->queries(fn () => $this->actingAs($boy)->getJson('/api/v1/calls')->assertOk());
        $blockQueries = array_filter($sql, fn (string $q): bool => str_contains($q, 'user_interactions'));
        $this->assertLessThanOrEqual(1, count($blockQueries), 'block lookups: '.implode(' | ', $blockQueries));
        $this->assertCount(2, array_filter($sql, fn (string $q): bool => str_contains($q, 'union all')), 'paginator count plus page select');
    }
}
