<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Events\AdminUsersUpdated;
use App\Events\MemberPageUpdated;
use App\Events\MemberPresenceChanged;
use App\Events\MemberPresencePatched;
use App\Models\ChatConversation;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\ChatMonitoringFixtures;
use Tests\TestCase;

/** Admin Chat Monitoring: message timeline, in-conversation search, read-only guarantees, audit and query scoping. */
final class AdminChatMonitoringMessagesTest extends TestCase
{
    use ChatMonitoringFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    /** @return array{0: int, 1: int, 2: int, 3: list<int>} [conversation, boy, girl, message ids oldest first] */
    private function timeline(int $count = 45): array
    {
        [$conversation, $boy, $girl] = $this->freshConversation('2026-12-01 12:00:00');
        $ids = [];
        $base = Carbon::parse('2026-11-30 08:00:00');
        for ($i = 0; $i < $count; $i++) {
            $fromBoy = $i % 2 === 0;
            $ids[] = $this->message($conversation, $fromBoy ? $boy : $girl, $fromBoy ? $girl : $boy, 'line '.$i, $base->copy()->addMinutes($i)->toDateTimeString());
        }

        return [$conversation, $boy, $girl, $ids];
    }

    /** @return list<int> */
    private function ids(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('data'), 'id');
    }

    // ---------------------------------------------------------------- messages

    public function test_a_removed_message_reads_as_removed_not_empty(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation('2026-12-01 12:00:00');
        $id = $this->message($conversation, $girl, $boy, '', '2026-12-01 12:00:00');
        DB::table('chat_messages')->where('id', $id)->update(['removed_at' => '2026-12-02 09:00:00']);
        $this->adminWithRole('super-admin');

        $this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertOk()->assertJsonPath('data.0.body', 'Message removed');
    }

    public function test_retained_removed_text_is_only_for_child_safety_reviewers(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation('2026-12-01 12:00:00');
        $id = $this->message($conversation, $girl, $boy, 'retained placeholder', '2026-12-01 12:00:00');
        DB::table('chat_messages')->where('id', $id)->update(['removed_at' => '2026-12-02 09:00:00']);
        $messages = "/admin/chat-monitoring/{$conversation}/messages";
        $preview = fn (): ?string => $this->get('/admin/chat-monitoring')->viewData('page')['props']['conversations']['data'][0]['preview'];

        $this->adminWithPermissions(['conversations.view', 'conversations.evidence.view']);
        $this->getJson($messages)->assertOk()->assertJsonPath('data.0.body', 'Message removed');
        $this->getJson($messages.'/search?q=retained')->assertOk()->assertJsonPath('data', []);
        $this->assertSame('Message removed', $preview());

        $this->adminWithPermissions(['conversations.view', 'conversations.evidence.view', 'reports.child_safety.review']);
        $this->getJson($messages)->assertOk()->assertJsonPath('data.0.body', 'retained placeholder');
        $this->getJson($messages.'/search?q=retained')->assertOk()->assertJsonPath('data.0.body', 'retained placeholder');
        $this->assertSame('retained placeholder', $preview());
    }

    public function test_latest_thirty_come_back_oldest_first_with_the_full_shape(): void
    {
        [$conversation, $boy, $girl, $ids] = $this->timeline();
        $this->adminWithRole('super-admin');

        $response = $this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertOk();

        $this->assertSame(array_slice($ids, -30), array_column($response->json('data'), 'id'));
        $this->assertTrue($response->json('hasOlder'));
        $this->assertFalse($response->json('hasNewer'));
        $first = $response->json('data.0');
        $this->assertSame(['body', 'createdAt', 'deliveredAt', 'id', 'readAt', 'reported', 'senderId', 'side', 'type'], collect($first)->keys()->sort()->values()->all());
        $this->assertSame('text', $first['type']);
        $this->assertFalse($first['reported']);
        $sides = collect($response->json('data'))->mapWithKeys(fn (array $m): array => [$m['id'] => [$m['senderId'], $m['side']]]);
        $this->assertSame([$boy, 'boy'], $sides[$ids[16]]);
        $this->assertSame([$girl, 'girl'], $sides[$ids[15]]);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    public function test_limit_is_clamped_by_validation_to_ten_through_fifty(): void
    {
        [$conversation, , , $ids] = $this->timeline(60);
        $this->adminWithRole('super-admin');

        $this->assertCount(10, $this->ids($this->getJson("/admin/chat-monitoring/{$conversation}/messages?limit=10")));
        $this->assertCount(50, $this->ids($this->getJson("/admin/chat-monitoring/{$conversation}/messages?limit=50")));
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages?limit=9")->assertStatus(422)->assertJsonValidationErrors('limit');
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages?limit=51")->assertStatus(422)->assertJsonValidationErrors('limit');
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages?limit=abc")->assertStatus(422);
        $this->assertSame(array_slice($ids, -12), $this->ids($this->getJson("/admin/chat-monitoring/{$conversation}/messages?limit=12")));
    }

    public function test_before_id_loads_older_messages_chronologically(): void
    {
        [$conversation, , , $ids] = $this->timeline();
        $this->adminWithRole('super-admin');

        $page = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?before_id={$ids[30]}")->assertOk();
        $this->assertSame(array_slice($ids, 0, 30), array_column($page->json('data'), 'id'));
        $this->assertFalse($page->json('hasOlder'), 'exactly the remaining 30 older messages');
        $this->assertTrue($page->json('hasNewer'));

        $partial = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?before_id={$ids[10]}")->assertOk();
        $this->assertSame(array_slice($ids, 0, 10), array_column($partial->json('data'), 'id'));
        $this->assertFalse($partial->json('hasOlder'));

        $more = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?before_id={$ids[40]}&limit=10")->assertOk();
        $this->assertSame(array_slice($ids, 30, 10), array_column($more->json('data'), 'id'));
        $this->assertTrue($more->json('hasOlder'));

        $none = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?before_id={$ids[0]}")->assertOk();
        $this->assertSame([], $none->json('data'));
        $this->assertFalse($none->json('hasOlder'));
    }

    public function test_after_id_loads_newer_messages_oldest_first(): void
    {
        [$conversation, , , $ids] = $this->timeline();
        $this->adminWithRole('super-admin');

        $tail = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?after_id={$ids[40]}")->assertOk();
        $this->assertSame(array_slice($ids, 41), array_column($tail->json('data'), 'id'));
        $this->assertFalse($tail->json('hasNewer'));
        $this->assertTrue($tail->json('hasOlder'));

        $page = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?after_id={$ids[0]}&limit=10")->assertOk();
        $this->assertSame(array_slice($ids, 1, 10), array_column($page->json('data'), 'id'));
        $this->assertTrue($page->json('hasNewer'));
    }

    public function test_around_returns_the_anchor_with_context_on_both_sides(): void
    {
        [$conversation, , , $ids] = $this->timeline();
        $this->adminWithRole('super-admin');

        $response = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?around={$ids[20]}")->assertOk();

        $this->assertSame(array_slice($ids, 5, 32), array_column($response->json('data'), 'id'), '16 up to and including the anchor, then 16 newer');
        $this->assertContains($ids[20], array_column($response->json('data'), 'id'));
        $this->assertTrue($response->json('hasOlder'));
        $this->assertTrue($response->json('hasNewer'));

        $first = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?around={$ids[0]}")->assertOk();
        $this->assertFalse($first->json('hasOlder'));
        $this->assertSame($ids[0], $first->json('data.0.id'));

        $last = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?around={$ids[44]}")->assertOk();
        $this->assertFalse($last->json('hasNewer'));
        $this->assertSame($ids[44], $last->json('data.15.id'));
    }

    public function test_around_with_a_message_of_another_conversation_or_none_is_not_found(): void
    {
        [$conversation] = $this->timeline(12);
        [$otherConversation, $otherBoy, $otherGirl] = $this->freshConversation();
        $foreign = $this->message($otherConversation, $otherBoy, $otherGirl, 'FOREIGN-BODY');
        $this->adminWithRole('super-admin');

        $response = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?around={$foreign}");
        $response->assertNotFound();
        $this->assertStringNotContainsString('FOREIGN-BODY', (string) $response->getContent());
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages?around=99999999")->assertNotFound();
    }

    public function test_cursor_ids_from_another_conversation_never_leak_its_messages(): void
    {
        [$conversation, , , $ids] = $this->timeline(12);
        [$otherConversation, $otherBoy, $otherGirl] = $this->freshConversation();
        $foreign = $this->message($otherConversation, $otherBoy, $otherGirl, 'FOREIGN-BODY');
        $this->adminWithRole('super-admin');

        $before = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?before_id=".($foreign + 1000))->assertOk();
        $this->assertSame($ids, array_column($before->json('data'), 'id'));
        $after = $this->getJson("/admin/chat-monitoring/{$conversation}/messages?after_id=0")->assertStatus(422);
        $this->assertStringNotContainsString('FOREIGN-BODY', (string) $before->getContent().(string) $after->getContent());
    }

    public function test_unknown_or_malformed_conversation_ids_are_not_found(): void
    {
        $this->adminWithRole('super-admin');

        $this->getJson('/admin/chat-monitoring/999999/messages')->assertNotFound();
        $this->getJson('/admin/chat-monitoring/999999/messages/search?q=hello')->assertNotFound();
        $this->getJson('/admin/chat-monitoring/abc/messages')->assertNotFound();
        $this->getJson('/admin/chat-monitoring/-1/messages')->assertNotFound();
    }

    public function test_mutually_exclusive_and_malformed_cursor_params_are_rejected(): void
    {
        [$conversation, , , $ids] = $this->timeline(12);
        $this->adminWithRole('super-admin');
        $base = "/admin/chat-monitoring/{$conversation}/messages";

        $this->getJson("{$base}?before_id={$ids[3]}&after_id={$ids[2]}")->assertStatus(422)->assertJsonValidationErrors(['before_id']);
        $this->getJson("{$base}?before_id={$ids[3]}&around={$ids[2]}")->assertStatus(422);
        $this->getJson("{$base}?after_id={$ids[3]}&around={$ids[2]}")->assertStatus(422);
        $this->getJson("{$base}?before_id=0")->assertStatus(422)->assertJsonValidationErrors('before_id');
        $this->getJson("{$base}?after_id=-3")->assertStatus(422);
        $this->getJson("{$base}?around=abc")->assertStatus(422)->assertJsonValidationErrors('around');
        $this->getJson("{$base}?before_id=1.5")->assertStatus(422);
        $this->getJson("{$base}?before_id[]=1")->assertStatus(422);
    }

    public function test_reported_flag_delivery_and_read_stamps_are_reported(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $plain = $this->message($conversation, $boy, $girl, 'plain', '2026-12-01 10:00:00');
        $flagged = $this->message($conversation, $girl, $boy, 'flagged', '2026-12-01 10:01:00', '2026-12-01 10:05:00', '2026-12-01 10:02:00');
        $report = $this->report($boy, $girl);
        $this->reportedMessage($report, $conversation, $flagged, $girl, 'flagged');
        $this->adminWithRole('super-admin');

        $data = collect($this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertOk()->json('data'))->keyBy('id');

        $this->assertFalse($data[$plain]['reported']);
        $this->assertNull($data[$plain]['readAt']);
        $this->assertNull($data[$plain]['deliveredAt']);
        $this->assertTrue($data[$flagged]['reported']);
        $this->assertStringStartsWith('2026-12-01T10:05:00', $data[$flagged]['readAt']);
        $this->assertStringStartsWith('2026-12-01T10:02:00', $data[$flagged]['deliveredAt']);
        $this->assertStringStartsWith('2026-12-01T10:01:00', $data[$flagged]['createdAt']);
    }

    public function test_reported_flag_is_hidden_without_reports_review_and_its_lookup_is_skipped(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $flagged = $this->message($conversation, $girl, $boy, 'flagged', '2026-12-01 10:01:00');
        $this->reportedMessage($this->report($boy, $girl), $conversation, $flagged, $girl, 'flagged');
        $this->adminWithPermissions(['conversations.view', 'conversations.evidence.view']);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $data = collect($this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertOk()->json('data'))->keyBy('id');

        $this->assertFalse($data[$flagged]['reported']);
        $this->assertSame([], array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'user_report_messages'))));
    }

    public function test_reported_flag_is_shown_with_reports_review_and_the_lookup_runs(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $flagged = $this->message($conversation, $girl, $boy, 'flagged', '2026-12-01 10:01:00');
        $this->reportedMessage($this->report($boy, $girl), $conversation, $flagged, $girl, 'flagged');
        $this->adminWithPermissions(['conversations.view', 'conversations.evidence.view', 'reports.review']);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $data = collect($this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertOk()->json('data'))->keyBy('id');

        $this->assertTrue($data[$flagged]['reported']);
        $this->assertNotEmpty(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'user_report_messages')));
    }

    public function test_html_in_a_message_body_is_returned_verbatim_as_json_text(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, '<img src=x onerror=alert(1)>');
        $this->adminWithRole('super-admin');

        $this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('data.0.body', '<img src=x onerror=alert(1)>');
    }

    // ---------------------------------------------------------------- search

    public function test_search_finds_matches_newest_first_with_the_documented_shape(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $a = $this->message($conversation, $boy, $girl, 'Lunch at noon?', '2026-11-01 10:00:00');
        $this->message($conversation, $girl, $boy, 'sure', '2026-11-01 10:01:00');
        $b = $this->message($conversation, $girl, $boy, 'after LUNCH then', '2026-11-02 10:00:00');
        $this->adminWithRole('super-admin');

        $response = $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=lunch")->assertOk();

        $this->assertSame([$b, $a], array_column($response->json('data'), 'id'));
        $this->assertSame(['body', 'createdAt', 'id', 'senderId', 'side'], collect($response->json('data.0'))->keys()->sort()->values()->all());
        $this->assertSame('girl', $response->json('data.0.side'));
        $this->assertSame($girl, $response->json('data.0.senderId'));
        $this->assertTrue($response->json('exhausted'));
        $this->assertNull($response->json('nextBeforeId'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([], $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=zzz-nothing")->assertOk()->json('data'));
    }

    public function test_search_treats_percent_underscore_and_bang_literally(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $percent = $this->message($conversation, $boy, $girl, 'discount 50% off');
        $this->message($conversation, $boy, $girl, 'discount 500 off');
        $underscore = $this->message($conversation, $girl, $boy, 'snake_case word');
        $this->message($conversation, $girl, $boy, 'snakeXcase word');
        $bang = $this->message($conversation, $girl, $boy, 'wow! amazing');
        $this->message($conversation, $girl, $boy, 'wow amazing');
        $this->adminWithRole('super-admin');
        $search = fn (string $q): array => array_column($this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?".http_build_query(['q' => $q]))->assertOk()->json('data'), 'id');

        $this->assertSame([$percent], $search('50%'));
        $this->assertSame([$percent], $search('% off'));
        $this->assertSame([$underscore], $search('snake_case'));
        $this->assertSame([$underscore], $search('e_c'));
        $this->assertSame([$bang], $search('wow!'));
        $this->assertSame([], $search('%%'), 'two percent signs are not a wildcard');
        $this->assertSame([], $search('__'), 'two underscores are not a wildcard');
        $this->assertSame([], $search('!!'));
    }

    public function test_search_validation_and_sender_scope(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $boyLine = $this->message($conversation, $boy, $girl, 'ping from boy');
        $girlLine = $this->message($conversation, $girl, $boy, 'ping from girl');
        $stranger = $this->member('Stranger');
        $this->adminWithRole('super-admin');
        $url = "/admin/chat-monitoring/{$conversation}/messages/search";

        $this->assertSame([$boyLine], $this->ids($this->getJson("{$url}?q=ping&sender_id={$boy}")));
        $this->assertSame([$girlLine], $this->ids($this->getJson("{$url}?q=ping&sender_id={$girl}")));
        $this->assertSame([$girlLine, $boyLine], $this->ids($this->getJson("{$url}?q=ping")));
        $this->getJson("{$url}?q=ping&sender_id={$stranger->id}")->assertStatus(422)->assertJsonValidationErrors('sender_id');
        $this->getJson("{$url}?q=ping&sender_id=0")->assertStatus(422);
        $this->getJson($url)->assertStatus(422)->assertJsonValidationErrors('q');
        $this->getJson("{$url}?q=a")->assertStatus(422)->assertJsonValidationErrors('q');
        $this->getJson("{$url}?q=".str_repeat('a', 101))->assertStatus(422)->assertJsonValidationErrors('q');
        $this->getJson("{$url}?q=ping&from=2026-13-45")->assertStatus(422)->assertJsonValidationErrors('from');
        $this->getJson("{$url}?q=ping&from=2026-11-05&to=2026-11-01")->assertStatus(422)->assertJsonValidationErrors('to');
        $this->getJson("{$url}?q=ping&before_id=0")->assertStatus(422);
    }

    public function test_search_filters_by_date_range_inclusively(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, 'note early', '2026-11-01 18:29:59');
        $start = $this->message($conversation, $boy, $girl, 'note start', '2026-11-01 18:30:00');
        $end = $this->message($conversation, $boy, $girl, 'note end', '2026-11-03 18:29:59');
        $this->message($conversation, $boy, $girl, 'note late', '2026-11-03 18:30:00');
        $this->adminWithRole('super-admin');
        $url = "/admin/chat-monitoring/{$conversation}/messages/search?q=note";

        $this->assertSame([$end, $start], $this->ids($this->getJson("{$url}&from=2026-11-02&to=2026-11-03")));
        $this->assertSame([$start], $this->ids($this->getJson("{$url}&from=2026-11-02&to=2026-11-02")));
        $this->assertCount(3, $this->ids($this->getJson("{$url}&from=2026-11-02")));
        $this->assertCount(3, $this->ids($this->getJson("{$url}&to=2026-11-03")));
    }

    public function test_search_pages_through_next_before_id_without_gaps_or_overlap(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $matches = [];
        for ($i = 0; $i < 45; $i++) {
            $matches[] = $this->message($conversation, $boy, $girl, 'ping '.$i);
            $this->message($conversation, $girl, $boy, 'noise '.$i);
        }
        $this->adminWithRole('super-admin');
        $url = "/admin/chat-monitoring/{$conversation}/messages/search?q=ping";
        $expected = array_reverse($matches);

        $one = $this->getJson($url)->assertOk();
        $this->assertSame(array_slice($expected, 0, 20), array_column($one->json('data'), 'id'));
        $this->assertFalse($one->json('exhausted'));
        $this->assertSame($expected[19], $one->json('nextBeforeId'));
        $this->assertNotNull($one->json('searchedBackTo'));

        $two = $this->getJson("{$url}&before_id=".$one->json('nextBeforeId'))->assertOk();
        $this->assertSame(array_slice($expected, 20, 20), array_column($two->json('data'), 'id'));
        $this->assertFalse($two->json('exhausted'));

        $three = $this->getJson("{$url}&before_id=".$two->json('nextBeforeId'))->assertOk();
        $this->assertSame(array_slice($expected, 40), array_column($three->json('data'), 'id'));
        $this->assertTrue($three->json('exhausted'));
        $this->assertNull($three->json('nextBeforeId'));
    }

    public function test_search_scans_at_most_two_thousand_newest_messages_per_request(): void
    {
        // 2,100 messages in one bulk insert (chunked): the real window size, not a reduced one.
        [$conversation, $boy, $girl] = $this->freshConversation();
        $rows = [];
        for ($i = 0; $i < 2100; $i++) {
            $isNeedle = in_array($i, [3, 100, 101], true);
            $rows[] = [
                'conversation_id' => $conversation, 'sender_id' => $boy, 'recipient_id' => $girl,
                'body' => $isNeedle ? 'needle '.$i : 'filler '.$i, 'idempotency_key' => (string) Str::uuid(),
                'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00',
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('chat_messages')->insert($chunk);
        }
        $this->assertSame(2100, DB::table('chat_messages')->count());
        $all = DB::table('chat_messages')->where('conversation_id', $conversation)->orderBy('id')->pluck('id')->all();
        // Index 100 is the 2000th newest message: the last row inside the first window. Indexes 3 and 101 straddle it.
        $this->adminWithRole('super-admin');
        $url = "/admin/chat-monitoring/{$conversation}/messages/search?q=needle";

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        });
        $first = $this->getJson($url)->assertOk();

        $this->assertSame([$all[101], $all[100]], array_column($first->json('data'), 'id'), 'only needles inside the newest 2000 rows');
        $this->assertFalse($first->json('exhausted'));
        $this->assertSame($all[100], $first->json('nextBeforeId'), 'continue below the window floor');
        $this->assertNotNull($first->json('searchedBackTo'));
        $bounded = array_values(array_filter($queries, static fn (array $q): bool => stripos($q['sql'], ' like ') !== false && str_contains($q['sql'], 'chat_messages')));
        $this->assertCount(1, $bounded);
        $this->assertStringContainsString('"id" >=', $bounded[0]['sql'], 'the LIKE is bounded by the window floor');
        $this->assertContains($all[100], $bounded[0]['bindings']);

        $second = $this->getJson("{$url}&before_id=".$first->json('nextBeforeId'))->assertOk();
        $this->assertSame([$all[3]], array_column($second->json('data'), 'id'));
        $this->assertTrue($second->json('exhausted'));
        $this->assertNull($second->json('nextBeforeId'));
    }

    public function test_search_floor_selects_only_the_id_and_searched_back_to_comes_from_a_primary_key_lookup(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $rows = [];
        for ($i = 0; $i < 2050; $i++) {
            $rows[] = [
                'conversation_id' => $conversation, 'sender_id' => $boy, 'recipient_id' => $girl, 'body' => 'filler '.$i,
                'idempotency_key' => (string) Str::uuid(),
                'created_at' => Carbon::parse('2026-10-01 00:00:00')->addSeconds($i)->toDateTimeString(), 'updated_at' => '2026-10-01 00:00:00',
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('chat_messages')->insert($chunk);
        }
        $all = DB::table('chat_messages')->where('conversation_id', $conversation)->orderBy('id')->pluck('id')->all();
        $this->adminWithRole('super-admin');

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        });
        $response = $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=nomatch")->assertOk();

        $floorId = $all[2050 - 2000];
        $this->assertSame([], $response->json('data'));
        $this->assertSame($floorId, $response->json('nextBeforeId'));
        $this->assertFalse($response->json('exhausted'));
        $this->assertStringStartsWith('2026-10-01T00:00:50', (string) $response->json('searchedBackTo'), 'created_at of the floor row (index 50)');

        $chat = array_values(array_filter($queries, static fn (array $q): bool => str_contains($q['sql'], 'from "chat_messages"')));
        $floorQuery = array_values(array_filter($chat, static fn (array $q): bool => str_contains($q['sql'], 'offset')));
        $this->assertCount(1, $floorQuery);
        $this->assertStringStartsWith('select "id" from "chat_messages"', $floorQuery[0]['sql'], 'the floor query is index-only');
        $pk = array_values(array_filter($chat, static fn (array $q): bool => str_contains($q['sql'], 'select "created_at" from "chat_messages" where "id" = ?')));
        $this->assertCount(1, $pk);
        $this->assertSame($floorId, array_values($pk[0]['bindings'])[0]);
        foreach ($chat as $q) {
            $this->assertTrue(str_contains($q['sql'], 'conversation_id') || str_contains($q['sql'], '"id" = ?'), 'unscoped chat_messages query: '.$q['sql']);
        }
    }

    // ---------------------------------------------------------------- read-only invariants

    /** @return array<string, mixed> */
    private function readOnlyWorld(): array
    {
        [$conversation, $boy, $girl] = $this->freshConversation('2026-11-20 09:00:00');
        $ids = [
            $this->message($conversation, $boy, $girl, 'unread one', '2026-11-20 08:00:00'),
            $this->message($conversation, $girl, $boy, 'delivered not read', '2026-11-20 08:30:00', null, '2026-11-20 08:31:00'),
            $this->message($conversation, $boy, $girl, 'read one', '2026-11-20 08:45:00', '2026-11-20 08:50:00', '2026-11-20 08:46:00'),
        ];
        $this->reportedMessage($this->report($girl, $boy), $conversation, $ids[0], $boy, 'unread one');
        $this->interaction($girl, $boy, 'chat_block');

        return ['conversation' => $conversation, 'ids' => $ids];
    }

    private function hitEveryEndpoint(int $conversation, array $ids): void
    {
        $base = "/admin/chat-monitoring/{$conversation}";
        $this->get('/admin/chat-monitoring')->assertOk();
        $this->get('/admin/chat-monitoring?status=blocked&reported=1&search=Member&sort=last_message')->assertOk();
        $this->get($base)->assertOk();
        $this->get("{$base}?message={$ids[0]}")->assertOk();
        $this->getJson("{$base}/messages")->assertOk();
        $this->getJson("{$base}/messages?before_id={$ids[2]}")->assertOk();
        $this->getJson("{$base}/messages?after_id={$ids[0]}")->assertOk();
        $this->getJson("{$base}/messages?around={$ids[1]}")->assertOk();
        $this->getJson("{$base}/messages/search?q=read")->assertOk();
    }

    /** @return array<string, mixed> */
    private function chatState(): array
    {
        return [
            'messages' => DB::table('chat_messages')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'conversations' => DB::table('chat_conversations')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'users' => DB::table('users')->orderBy('id')->get(['id', 'last_seen_at', 'updated_at'])->map(fn (object $row): array => (array) $row)->all(),
            'interactions' => DB::table('user_interactions')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'reports' => DB::table('user_reports')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'report_messages' => DB::table('user_report_messages')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        ];
    }

    public function test_no_endpoint_changes_receipts_conversation_timestamps_or_any_chat_row(): void
    {
        $world = $this->readOnlyWorld();
        $this->adminWithRole('super-admin');
        $this->travel(2)->hours();
        $before = $this->chatState();

        $this->hitEveryEndpoint($world['conversation'], $world['ids']);

        $after = $this->chatState();
        $this->assertSame($before, $after, 'read_at, delivered_at, updated_at and every other chat row stay byte for byte the same');
        $this->assertNull(DB::table('chat_messages')->where('id', $world['ids'][0])->value('read_at'));
        $this->assertNull(DB::table('chat_messages')->where('id', $world['ids'][0])->value('delivered_at'));
        $this->assertSame('2026-11-20 09:00:00', DB::table('chat_conversations')->where('id', $world['conversation'])->value('updated_at'));
    }

    public function test_no_event_notification_job_or_broadcast_is_produced(): void
    {
        $world = $this->readOnlyWorld();
        $this->adminWithRole('super-admin');
        Event::fake([MemberPageUpdated::class, MemberPresenceChanged::class, MemberPresencePatched::class, AdminUsersUpdated::class]);
        Notification::fake();
        Bus::fake();
        Queue::fake();

        $this->hitEveryEndpoint($world['conversation'], $world['ids']);

        Event::assertNotDispatched(MemberPageUpdated::class);
        Event::assertNotDispatched(MemberPresenceChanged::class);
        Event::assertNotDispatched(MemberPresencePatched::class);
        Event::assertNotDispatched(AdminUsersUpdated::class);
        Notification::assertNothingSent();
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
    }

    public function test_no_application_event_or_model_write_event_fires_for_chat_data(): void
    {
        $world = $this->readOnlyWorld();
        $this->adminWithRole('super-admin');
        $names = [];
        Event::listen('*', static function (string $name) use (&$names): void {
            $names[] = $name;
        });

        $this->hitEveryEndpoint($world['conversation'], $world['ids']);

        $this->assertNotEmpty($names, 'the wildcard listener saw framework events, so it was really attached');
        $appEvents = array_values(array_filter($names, static fn (string $n): bool => str_starts_with($n, 'App\\Events\\')));
        $this->assertSame([], $appEvents);
        $broadcasts = array_values(array_filter($names, static fn (string $n): bool => str_contains($n, 'Broadcast') || str_starts_with($n, 'Illuminate\\Notifications\\')));
        $this->assertSame([], $broadcasts);
        $writes = array_values(array_filter($names, static fn (string $n): bool => (bool) preg_match('/^eloquent\.(creating|created|updating|updated|saving|saved|deleting|deleted): App\\\\Models\\\\(?!AdminAuditLog)/', $n)));
        $this->assertSame([], $writes, 'the only model write is the audit log');
    }

    // ---------------------------------------------------------------- audit

    public function test_each_show_writes_one_viewed_row_with_the_admin_and_conversation(): void
    {
        [$conversation] = $this->freshConversation();
        $admin = $this->adminWithRole('super-admin');

        $this->get("/admin/chat-monitoring/{$conversation}")->assertOk();
        $rows = DB::table('admin_audit_logs')->where('action', 'conversations.viewed')->get();
        $this->assertCount(1, $rows);
        $this->assertSame($admin->id, (int) $rows[0]->admin_user_id);
        $this->assertSame(ChatConversation::class, $rows[0]->subject_type);
        $this->assertSame((string) $conversation, $rows[0]->subject_id);
        $this->assertSame('succeeded', $rows[0]->result);

        $this->get("/admin/chat-monitoring/{$conversation}")->assertOk();
        $this->assertSame(2, DB::table('admin_audit_logs')->where('action', 'conversations.viewed')->count(), 'one row per show');
    }

    public function test_message_views_and_searches_are_audited_once_per_ten_minutes_per_conversation(): void
    {
        [$one, $boy, $girl] = $this->freshConversation();
        [$two] = $this->freshConversation();
        $this->message($one, $boy, $girl, 'hello there');
        $this->adminWithRole('super-admin');
        $count = fn (string $action): int => DB::table('admin_audit_logs')->where('action', $action)->count();

        $this->getJson("/admin/chat-monitoring/{$one}/messages")->assertOk();
        $this->getJson("/admin/chat-monitoring/{$one}/messages?before_id=99999")->assertOk();
        $this->getJson("/admin/chat-monitoring/{$one}/messages/search?q=hello")->assertOk();
        $this->getJson("/admin/chat-monitoring/{$one}/messages/search?q=there")->assertOk();
        $this->assertSame(1, $count('conversations.messages_viewed'));
        $this->assertSame(1, $count('conversations.messages_searched'));

        $this->getJson("/admin/chat-monitoring/{$two}/messages")->assertOk();
        $this->getJson("/admin/chat-monitoring/{$two}/messages/search?q=hello")->assertOk();
        $this->assertSame(2, $count('conversations.messages_viewed'), 'another conversation is audited on its own');
        $this->assertSame(2, $count('conversations.messages_searched'));

        $this->travel(11)->minutes();
        $this->getJson("/admin/chat-monitoring/{$one}/messages")->assertOk();
        $this->getJson("/admin/chat-monitoring/{$one}/messages/search?q=hello")->assertOk();
        $this->assertSame(3, $count('conversations.messages_viewed'), 'after the window a new row is written');
        $this->assertSame(3, $count('conversations.messages_searched'));
    }

    public function test_audit_rows_never_contain_message_text_or_the_search_term(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, 'ULTRASECRET-BODY-9137 more text');
        $this->reportedMessage($this->report($girl, $boy), $conversation, null, $boy, 'ULTRASECRET-BODY-9137 snapshot');
        $this->adminWithRole('super-admin');

        $this->get('/admin/chat-monitoring')->assertOk();
        $this->get("/admin/chat-monitoring/{$conversation}")->assertOk();
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertOk();
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=SEARCHTERM-4471")->assertOk();
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=ULTRASECRET-BODY-9137&sender_id={$boy}&from=2026-01-01")->assertOk();

        $dump = DB::table('admin_audit_logs')->get()->toJson();
        $this->assertStringNotContainsString('ULTRASECRET', $dump);
        $this->assertStringNotContainsString('SEARCHTERM', $dump);
        $this->assertStringNotContainsString('snapshot', $dump);
        $searched = DB::table('admin_audit_logs')->where('action', 'conversations.messages_searched')->first();
        $this->assertSame(['term_length' => 15, 'sender_filter' => false, 'has_date' => false], json_decode((string) $searched->after_values, true));
        $viewed = DB::table('admin_audit_logs')->where('action', 'conversations.messages_viewed')->first();
        $this->assertSame(['mode' => 'latest', 'anchor_id' => null], json_decode((string) $viewed->after_values, true));
        $previews = DB::table('admin_audit_logs')->where('action', 'conversations.previews_viewed')->first();
        $this->assertSame(['conversation_ids' => [$conversation]], json_decode((string) $previews->after_values, true));
    }

    public function test_preview_views_are_audited_once_per_window_and_only_for_evidence_admins(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, 'hello');
        $this->adminWithRole('super-admin');

        $this->get('/admin/chat-monitoring')->assertOk();
        $this->get('/admin/chat-monitoring')->assertOk();
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'conversations.previews_viewed')->count());

        $this->adminWithRole('operations-admin');
        $this->get('/admin/chat-monitoring?sort=oldest')->assertOk();
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'conversations.previews_viewed')->count(), 'metadata-only admins see no previews and write no preview audit');
    }

    // ---------------------------------------------------------------- query scoping

    public function test_every_chat_messages_query_is_scoped_by_conversation_or_a_primary_key_range(): void
    {
        $world = $this->readOnlyWorld();
        [$extra, $boy, $girl] = $this->freshConversation();
        $this->message($extra, $boy, $girl, 'extra');
        $this->adminWithRole('super-admin');
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->hitEveryEndpoint($world['conversation'], $world['ids']);
        foreach (['active', 'empty', 'blocked', 'blocked_chat', 'blocked_all'] as $status) {
            $this->get('/admin/chat-monitoring?status='.$status)->assertOk();
        }
        $this->get('/admin/chat-monitoring?search=Member&sort=last_message')->assertOk();
        $this->getJson("/admin/chat-monitoring/{$world['conversation']}/messages/search?q=one&sender_id=99999999")->assertStatus(422);
        $this->getJson("/admin/chat-monitoring/{$world['conversation']}/messages/search?q=one&from=2026-01-01&to=2026-12-31")->assertOk();
        Cache::flush();
        $this->get('/admin/chat-monitoring')->assertOk();

        $touched = array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'chat_messages')));
        $this->assertGreaterThan(10, count($touched), 'the module really queried chat_messages');
        $unscoped = array_values(array_filter($touched, static function (string $sql): bool {
            return ! str_contains($sql, 'conversation_id')
                && ! preg_match('/where "id" >= \?/', $sql)
                && ! preg_match('/^select (min|max)\("id"\) as aggregate from "chat_messages"$/i', $sql); // PK endpoint probes of the stats binary search
        }));
        $this->assertSame([], $unscoped, 'chat_messages queries without conversation_id or a PK range: '.json_encode($unscoped));
    }
}
