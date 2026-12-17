<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminUser;
use App\Models\User;
use App\Services\Admin\AdminMfaService;
use App\Services\Admin\ChatMonitoringService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Concerns\ChatMonitoringFixtures;
use Tests\TestCase;

/** Admin Chat Monitoring: access control, conversation list, stats and the report page link. */
final class AdminChatMonitoringTest extends TestCase
{
    use ChatMonitoringFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    // ---------------------------------------------------------------- permissions

    public function test_without_conversations_view_every_route_is_forbidden(): void
    {
        [$conversation] = $this->freshConversation();
        $this->adminWithPermissions(['dashboard.view']);

        $this->get('/admin/chat-monitoring')->assertForbidden();
        $this->get("/admin/chat-monitoring/{$conversation}")->assertForbidden();
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertForbidden();
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=hello")->assertForbidden();
    }

    public function test_metadata_permission_alone_cannot_read_content_previews_or_snapshots(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $messageId = $this->message($conversation, $boy, $girl, 'PRIVATE-BODY-ALPHA');
        $report = $this->report($girl, $boy);
        $this->reportedMessage($report, $conversation, $messageId, $boy, 'PRIVATE-SNAPSHOT-BETA');
        $this->adminWithRole('operations-admin');

        $response = $this->get('/admin/chat-monitoring');
        $props = $this->props($response);
        $this->assertNull($props['conversations']['data'][0]['preview']);
        $this->assertFalse($props['previewsLocked']);
        $this->assertNull($props['confirmUrl']);
        $this->assertFalse($props['can']['viewMessages']);
        $response->assertDontSee('PRIVATE-BODY-ALPHA', false);

        $show = $this->get("/admin/chat-monitoring/{$conversation}");
        $showProps = $this->props($show);
        $this->assertCount(1, $showProps['detail']['moderation']['reportedMessages']);
        $row = $showProps['detail']['moderation']['reportedMessages'][0];
        $this->assertNull($row['snapshot']);
        $this->assertTrue($row['originalAvailable']);
        $this->assertFalse($showProps['can']['viewMessages']);
        $show->assertDontSee('PRIVATE-SNAPSHOT-BETA', false);
        $show->assertDontSee('PRIVATE-BODY-ALPHA', false);

        $this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertForbidden();
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=PRIVATE")->assertForbidden();
    }

    public function test_evidence_permission_sees_previews_and_snapshots(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $long = str_repeat('x', 300);
        $this->message($conversation, $boy, $girl, 'earlier');
        $messageId = $this->message($conversation, $girl, $boy, $long);
        $report = $this->report($boy, $girl);
        $this->reportedMessage($report, $conversation, $messageId, $girl, 'SNAPSHOT-VISIBLE');
        $this->adminWithRole('super-admin');

        $props = $this->props($this->get('/admin/chat-monitoring'));
        $preview = $props['conversations']['data'][0]['preview'];
        $this->assertStringStartsWith('xxxx', $preview);
        $this->assertLessThanOrEqual(123, mb_strlen($preview), 'preview is cut to 120 characters plus an ellipsis');
        $this->assertTrue($props['can']['viewMessages']);

        $show = $this->props($this->get("/admin/chat-monitoring/{$conversation}"));
        $this->assertSame('SNAPSHOT-VISIBLE', $show['detail']['moderation']['reportedMessages'][0]['snapshot']);
    }

    public function test_member_sessions_and_tokens_cannot_reach_any_route(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, 'MEMBER-MUST-NOT-READ');
        $member = User::query()->findOrFail($boy);
        $urls = [
            '/admin/chat-monitoring',
            "/admin/chat-monitoring/{$conversation}",
            "/admin/chat-monitoring/{$conversation}/messages",
            "/admin/chat-monitoring/{$conversation}/messages/search?q=MEMBER",
        ];

        // Member web session (web guard).
        $this->actingAs($member);
        foreach ($urls as $url) {
            $response = $this->getJson($url);
            $this->assertContains($response->getStatusCode(), [302, 401, 403], "web session {$url}");
            $this->assertStringNotContainsString('MEMBER-MUST-NOT-READ', (string) $response->getContent(), $url);
        }
        $this->get('/admin/chat-monitoring')->assertRedirect('/admin/login');

        // Member Sanctum token.
        Sanctum::actingAs($member, ['*']);
        foreach ($urls as $url) {
            $response = $this->getJson($url, ['Authorization' => 'Bearer not-a-real-token']);
            $this->assertContains($response->getStatusCode(), [302, 401, 403], "sanctum {$url}");
            $this->assertStringNotContainsString('MEMBER-MUST-NOT-READ', (string) $response->getContent(), $url);
        }
    }

    public function test_anonymous_requests_are_turned_away(): void
    {
        [$conversation] = $this->freshConversation();

        $this->get('/admin/chat-monitoring')->assertRedirect('/admin/login');
        $this->get("/admin/chat-monitoring/{$conversation}")->assertRedirect('/admin/login');
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertUnauthorized();
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=hi")->assertUnauthorized();
    }

    public function test_route_middleware_carries_no_store_step_up_and_throttles(): void
    {
        $expected = [
            'admin.chat-monitoring.index' => ['throttle:60,1,admin-chatmon-pages', false],
            'admin.chat-monitoring.show' => ['throttle:60,1,admin-chatmon-pages', false],
            'admin.chat-monitoring.messages' => ['throttle:120,1,admin-chatmon-messages', true],
            'admin.chat-monitoring.search' => ['throttle:30,1,admin-chatmon-search', true],
        ];

        foreach ($expected as $name => [$throttle, $contentRoute]) {
            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();
            $this->assertContains('admin.no-store', $middleware, $name);
            $this->assertContains('admin.permission:conversations.view', $middleware, $name);
            $this->assertContains($throttle, $middleware, $name);
            $this->assertContains('auth:admin', $middleware, $name);
            if ($contentRoute) {
                $this->assertContains('admin.mfa.recent', $middleware, $name);
                $this->assertContains('admin.permission:conversations.evidence.view', $middleware, $name);
            }
        }
    }

    public function test_search_is_actually_rate_limited(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, 'hello');
        $this->adminWithRole('super-admin');

        for ($i = 0; $i < 30; $i++) {
            $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=hello")->assertOk();
        }
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=hello")->assertStatus(429);
    }

    public function test_stale_mfa_locks_previews_and_content_routes_but_not_metadata(): void
    {
        config(['admin.mfa.enforced' => true]);
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, 'LOCKED-BODY');
        $admin = $this->makeAdmin('super-admin');
        $admin->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32)])->save();
        app(AdminMfaService::class)->confirmEnrolment($admin);
        $admin = $admin->fresh();

        $this->verifiedSession($admin, 11 * 60);
        $messages = $this->getJson("/admin/chat-monitoring/{$conversation}/messages", ['Referer' => 'http://localhost/admin/chat-monitoring/'.$conversation]);
        $messages->assertStatus(423)->assertJsonStructure(['message', 'redirect']);
        $this->assertStringContainsString('/admin/mfa/confirm', (string) $messages->json('redirect'));
        $this->assertStringNotContainsString('LOCKED-BODY', (string) $messages->getContent());

        $this->verifiedSession($admin, 11 * 60);
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=LOCKED")->assertStatus(423)->assertJsonStructure(['redirect']);

        $this->verifiedSession($admin, 11 * 60);
        $page = $this->get('/admin/chat-monitoring');
        $props = $this->props($page);
        $this->assertTrue($props['previewsLocked']);
        $this->assertStringContainsString('/admin/mfa/confirm', (string) $props['confirmUrl']);
        $this->assertNull($props['conversations']['data'][0]['preview']);
        $page->assertDontSee('LOCKED-BODY', false);
        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'conversations.previews_viewed')->count());

        $this->reportedMessage($this->report($girl, $boy), $conversation, null, $boy, 'LOCKED-SNAPSHOT');
        $this->verifiedSession($admin, 11 * 60);
        $show = $this->get("/admin/chat-monitoring/{$conversation}");
        $show->assertOk()->assertDontSee('LOCKED-SNAPSHOT', false);
        $showProps = $this->props($show);
        $this->assertTrue($showProps['contentLocked']);
        $this->assertStringContainsString('/admin/mfa/confirm', (string) $showProps['confirmUrl']);
        $this->assertNull($showProps['detail']['moderation']['reportedMessages'][0]['snapshot']);

        // A fresh check opens everything again.
        $this->verifiedSession($admin, 60);
        $fresh = $this->props($this->get('/admin/chat-monitoring'));
        $this->assertFalse($fresh['previewsLocked']);
        $this->assertNull($fresh['confirmUrl']);
        $this->assertSame('LOCKED-BODY', $fresh['conversations']['data'][0]['preview']);
        $this->verifiedSession($admin, 60);
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertOk()->assertJsonPath('data.0.body', 'LOCKED-BODY');
    }

    public function test_detail_hides_report_and_block_identity_without_report_permissions(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, 'hi');
        $this->reportedMessage($this->report($girl, $boy), $conversation, null, $boy, 'RESTRICTED-SNAPSHOT');
        DB::table('user_interactions')->insert(['user_id' => $girl, 'target_user_id' => $boy, 'type' => 'chat_block', 'created_at' => now(), 'updated_at' => now()]);

        $this->adminWithPermissions(['conversations.view', 'conversations.evidence.view']);
        $show = $this->get("/admin/chat-monitoring/{$conversation}");
        $moderation = $this->props($show)['detail']['moderation'];
        $show->assertDontSee('RESTRICTED-SNAPSHOT', false);
        $this->assertTrue($moderation['restricted']);
        $this->assertSame(['reportedMessages' => 1, 'reportsBetween' => 1], $moderation['reportSummary']);
        $this->assertSame([], $moderation['reportedMessages']);
        $this->assertSame([], $moderation['reportsBetween']);
        $this->assertSame([['scope' => 'chat', 'since' => $moderation['blocks'][0]['since']]], $moderation['blocks']);

        $this->adminWithPermissions(['conversations.view', 'reports.review']);
        $moderation = $this->props($this->get("/admin/chat-monitoring/{$conversation}"))['detail']['moderation'];
        $this->assertFalse($moderation['restricted']);
        $this->assertCount(1, $moderation['reportedMessages']);
        $this->assertNull($moderation['reportedMessages'][0]['snapshot']);
        $this->assertNull($moderation['reportsBetween'][0]['reporterId']);
        $this->assertNull($moderation['reportsBetween'][0]['reportedId']);
        $this->assertSame($girl, $moderation['blocks'][0]['blockerId']);
    }

    // ---------------------------------------------------------------- list

    public function test_list_pages_by_cursor_twenty_at_a_time_newest_activity_first(): void
    {
        $base = Carbon::parse('2026-12-01 12:00:00');
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            [$ids[]] = $this->freshConversation($base->copy()->subMinutes($i)->toDateTimeString());
        }
        $this->adminWithRole('super-admin');

        $page1 = $this->props($this->get('/admin/chat-monitoring'))['conversations'];
        $this->assertSame(array_slice($ids, 0, 20), array_column($page1['data'], 'id'));
        $this->assertSame(20, $page1['per_page']);
        $this->assertNotNull($page1['next_cursor']);
        $this->assertNull($page1['prev_cursor']);
        $this->assertArrayNotHasKey('total', $page1, 'cursor pagination does no total COUNT');

        $page2 = $this->props($this->get('/admin/chat-monitoring?'.http_build_query(['cursor' => $page1['next_cursor']])))['conversations'];
        $this->assertSame(array_slice($ids, 20), array_column($page2['data'], 'id'));
        $this->assertNull($page2['next_cursor']);
        $this->assertNotNull($page2['prev_cursor']);

        $back = $this->props($this->get('/admin/chat-monitoring?'.http_build_query(['cursor' => $page2['prev_cursor']])))['conversations'];
        $this->assertSame(array_slice($ids, 0, 20), array_column($back['data'], 'id'));
    }

    private function forgedCursor(array $payload): string
    {
        return rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badCursorPayloads(): array
    {
        return [
            'array updated_at' => [['updated_at' => ['x'], 'id' => 5, '_pointsToNextItems' => true]],
            'array id' => [['updated_at' => '2026-12-01 10:00:00', 'id' => [1], '_pointsToNextItems' => true]],
            'non numeric id' => [['updated_at' => '2026-12-01 10:00:00', 'id' => 'abc', '_pointsToNextItems' => true]],
            'object updated_at' => [['updated_at' => ['a' => 'b'], 'id' => 1, '_pointsToNextItems' => false]],
            'missing flag' => [['updated_at' => '2026-12-01 10:00:00', 'id' => 1]],
            'string flag' => [['updated_at' => '2026-12-01 10:00:00', 'id' => 1, '_pointsToNextItems' => 'yes']],
            'garbage date' => [['updated_at' => 'not a date', 'id' => 1, '_pointsToNextItems' => true]],
            'missing id' => [['updated_at' => '2026-12-01 10:00:00', '_pointsToNextItems' => true]],
            'empty object' => [[]],
        ];
    }

    #[DataProvider('badCursorPayloads')]
    public function test_forged_cursor_payloads_open_page_one_and_never_500(array $payload): void
    {
        $base = Carbon::parse('2026-12-01 12:00:00');
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            [$ids[]] = $this->freshConversation($base->copy()->subMinutes($i)->toDateTimeString());
        }
        $this->adminWithRole('super-admin');

        $page = $this->props($this->get('/admin/chat-monitoring?'.http_build_query(['cursor' => $this->forgedCursor($payload)])))['conversations'];

        $this->assertSame($ids, array_column($page['data'], 'id'));
    }

    public function test_raw_garbage_cursors_open_page_one(): void
    {
        [$id] = $this->freshConversation('2026-12-01 12:00:00');
        $this->adminWithRole('super-admin');

        foreach (['%%%', 'abc', base64_encode('not json'), base64_encode('"str"'), base64_encode('[1,2]')] as $cursor) {
            $page = $this->props($this->get('/admin/chat-monitoring?'.http_build_query(['cursor' => $cursor])))['conversations'];
            $this->assertSame([$id], array_column($page['data'], 'id'), 'cursor '.$cursor);
        }
        $this->get('/admin/chat-monitoring?cursor[]=x')->assertStatus(302);
    }

    public function test_valid_cursor_with_extra_keys_pages_correctly(): void
    {
        $base = Carbon::parse('2026-12-01 12:00:00');
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            [$ids[]] = $this->freshConversation($base->copy()->subMinutes($i)->toDateTimeString());
        }
        $this->adminWithRole('super-admin');

        $page1 = $this->props($this->get('/admin/chat-monitoring'))['conversations'];
        $decoded = json_decode((string) base64_decode(strtr($page1['next_cursor'], '-_', '+/'), true), true);
        $decoded['extra'] = ['junk' => 1];
        $page2 = $this->props($this->get('/admin/chat-monitoring?'.http_build_query(['cursor' => $this->forgedCursor($decoded)])))['conversations'];

        $this->assertSame(array_slice($ids, 20), array_column($page2['data'], 'id'));
    }

    public function test_equal_activity_times_break_ties_by_id_in_the_chosen_direction(): void
    {
        $at = '2026-11-20 10:00:00';
        [$a] = $this->freshConversation($at);
        [$b] = $this->freshConversation($at);
        [$c] = $this->freshConversation($at);
        $this->adminWithRole('super-admin');

        $this->assertSame([$c, $b, $a], array_column($this->props($this->get('/admin/chat-monitoring'))['conversations']['data'], 'id'));
        $this->assertSame([$a, $b, $c], array_column($this->props($this->get('/admin/chat-monitoring?sort=oldest'))['conversations']['data'], 'id'));
    }

    public function test_row_carries_participants_counts_reports_and_status(): void
    {
        $boy = $this->member('Row Boy', ['status' => 'active', 'is_verified' => true]);
        $girl = $this->member('', ['status' => 'suspended']);
        $conversation = $this->conversation($boy->id, $girl->id, '2026-12-02 09:00:00', createdAt: '2026-11-01 09:00:00');
        $this->message($conversation, $boy->id, $girl->id, 'one');
        $this->message($conversation, $girl->id, $boy->id, 'two');
        $first = $this->message($conversation, $boy->id, $girl->id, 'three', '2026-12-02 09:00:00');
        $open = $this->report($girl->id, $boy->id, 'open');
        $resolved = $this->report($girl->id, $boy->id, 'resolved');
        $this->reportedMessage($open, $conversation, $first, $boy->id, 'snap');
        $this->reportedMessage($resolved, $conversation, $first, $boy->id, 'snap');
        $this->adminWithRole('super-admin');

        $row = $this->props($this->get('/admin/chat-monitoring'))['conversations']['data'][0];

        $this->assertSame($conversation, $row['id']);
        $this->assertSame($boy->id, $row['participants']['boy']['id']);
        $this->assertSame('Row Boy', $row['participants']['boy']['name']);
        $this->assertTrue($row['participants']['boy']['isVerified']);
        $this->assertSame('Unnamed user', $row['participants']['girl']['name']);
        $this->assertSame('suspended', $row['participants']['girl']['status']);
        $this->assertSame(3, $row['messageCount']);
        $this->assertSame('active', $row['status']);
        $this->assertSame(['total' => 2, 'open' => 1], $row['reports']);
        $this->assertSame('three', $row['preview']);
        $this->assertStringStartsWith('2026-12-02T09:00:00', $row['lastActivityAt']);
    }

    public function test_participant_photo_and_profile_links_follow_user_permissions(): void
    {
        $boy = $this->member('Photo Boy', ['profile_image_path' => 'profiles/boy.jpg']);
        $girl = $this->member('Photo Girl', ['profile_image_path' => null]);
        $this->conversation($boy->id, $girl->id);

        $this->adminWithRole('super-admin');
        $row = $this->props($this->get('/admin/chat-monitoring'))['conversations']['data'][0];
        $this->assertStringContainsString('profile-image', (string) $row['participants']['boy']['photoUrl']);
        $this->assertNull($row['participants']['girl']['photoUrl'], 'no photo, no url');
        $this->assertNotNull($row['participants']['boy']['profileUrl']);

        $this->adminWithRole('customer-support');
        $row = $this->props($this->get('/admin/chat-monitoring'))['conversations']['data'][0];
        $this->assertNull($row['participants']['boy']['photoUrl'], 'customer support has no users.profile.view');
        $this->assertNotNull($row['participants']['boy']['profileUrl']);

        $this->adminWithPermissions(['conversations.view', 'users.profile.view']);
        $row = $this->props($this->get('/admin/chat-monitoring'))['conversations']['data'][0];
        $this->assertNull($row['participants']['boy']['photoUrl'], 'the image route also needs users.view');

        $this->adminWithPermissions(['conversations.view']);
        $row = $this->props($this->get('/admin/chat-monitoring'))['conversations']['data'][0];
        $this->assertNull($row['participants']['boy']['photoUrl']);
        $this->assertNull($row['participants']['boy']['profileUrl']);
    }

    /** @return array<string, int> */
    private function filterWorld(): array
    {
        $now = Carbon::now();
        $make = function (int $id, string $boy, string $girl, int $daysAgo, bool $messages) use ($now): array {
            $boyUser = $this->member($boy);
            $girlUser = $this->member($girl);
            $conversation = $this->conversation($boyUser->id, $girlUser->id, $now->copy()->subDays($daysAgo)->setTime(12, 0)->toDateTimeString(), $id);
            if ($messages) {
                $this->message($conversation, $boyUser->id, $girlUser->id, 'hello '.$id, $now->copy()->subDays($daysAgo)->setTime(12, 0)->toDateTimeString());
            }

            return [$boyUser->id, $girlUser->id];
        };

        [$aBoy] = $make(7101, 'Anil Rao', 'Priya Shah', 1, true);
        $make(7102, 'Bala Nair', 'Chitra Iyer', 3, false);
        [$cBoy, $cGirl] = $make(7103, 'Dev Patel', 'Esha Rao', 5, true);
        [$dBoy, $dGirl] = $make(7104, 'Farhan Ali', 'Gita Rao', 7, true);
        [$eBoy, $eGirl] = $make(7105, 'Hari Om', 'Indu Das', 9, true);
        [$fBoy, $fGirl] = $make(7106, 'Jay Sen', 'Kiran Pal', 11, true);

        $this->interaction($cBoy, $cGirl, 'block');
        $this->interaction($dGirl, $dBoy, 'chat_block');
        $this->interaction($eBoy, $eGirl, 'block');
        $this->interaction($eGirl, $eBoy, 'chat_block');
        $openReport = $this->report($fGirl, $fBoy, 'open');
        $this->reportedMessage($openReport, 7106, null, $fBoy, 'reported snapshot');

        return ['aBoy' => $aBoy, 'fBoy' => $fBoy, 'fGirl' => $fGirl];
    }

    /** @return list<int> */
    private function listIds(string $query): array
    {
        return array_column($this->props($this->get('/admin/chat-monitoring'.$query))['conversations']['data'], 'id');
    }

    public function test_search_matches_conversation_id_user_id_and_names(): void
    {
        $world = $this->filterWorld();
        $this->adminWithRole('super-admin');

        $this->assertSame([7106], $this->listIds('?search=7106'));
        $this->assertSame([7101], $this->listIds('?search='.$world['aBoy']));
        $this->assertSame([7106], $this->listIds('?search='.$world['fGirl']));
        $this->assertSame([7101, 7103, 7104], $this->listIds('?search=Rao'));
        $this->assertSame([7101, 7103, 7104], $this->listIds('?search=rao'));
        $this->assertSame([], $this->listIds('?search=Nobody'));
        $this->assertSame([], $this->listIds('?search='.urlencode('%')), 'a lone percent sign is literal, not a wildcard');
        $this->assertSame([], $this->listIds('?search='.urlencode('_')), 'a lone underscore is literal, not a wildcard');
        $props = $this->props($this->get('/admin/chat-monitoring?search=Rao'));
        $this->assertFalse($props['nameMatchesCapped']);
        $this->assertSame('Rao', $props['filters']['search']);
    }

    public function test_name_search_reports_when_the_match_list_is_capped(): void
    {
        // 52 members match the name, but only 18 of them chat, so the page itself stays below one page of 20.
        for ($i = 0; $i < 52; $i++) {
            $boy = $this->member('Capname '.$i);
            if ($i < 18) {
                $this->conversation($boy->id, $this->member('Pair '.$i)->id);
            }
        }
        $this->adminWithRole('super-admin');

        $props = $this->props($this->get('/admin/chat-monitoring?search=Capname'));
        $this->assertTrue($props['nameMatchesCapped']);
    }

    public function test_reported_status_and_date_filters(): void
    {
        $this->filterWorld();
        $this->adminWithRole('super-admin');

        $this->assertSame([7106], $this->listIds('?reported=1'));
        $this->assertCount(6, $this->listIds('?reported=0'), 'reported=0 means no filter');

        $this->assertSame([7102, 7103], $this->listIds('?'.http_build_query(['from' => now()->subDays(6)->toDateString(), 'to' => now()->subDays(2)->toDateString()])));
        $this->assertSame([7101, 7102, 7103], $this->listIds('?'.http_build_query(['from' => now()->subDays(6)->toDateString()])));
        $this->assertSame([7105, 7106], $this->listIds('?'.http_build_query(['to' => now()->subDays(9)->toDateString()])));

        $this->assertSame([7101, 7106], $this->listIds('?status=active'));
        $this->assertSame([7102], $this->listIds('?status=empty'));
        $this->assertSame([7103, 7104, 7105], $this->listIds('?status=blocked'));
        $this->assertSame([7104], $this->listIds('?status=blocked_chat'));
        $this->assertSame([7103, 7105], $this->listIds('?status=blocked_all'));
        $this->assertSame([7106], $this->listIds('?status=active&reported=1'));
    }

    public function test_row_status_precedence_blocked_all_then_blocked_chat_then_empty_then_active(): void
    {
        $this->filterWorld();
        $this->adminWithRole('super-admin');

        $rows = collect($this->props($this->get('/admin/chat-monitoring'))['conversations']['data'])->pluck('status', 'id')->all();
        $this->assertSame([7101 => 'active', 7102 => 'empty', 7103 => 'blocked_all', 7104 => 'blocked_chat', 7105 => 'blocked_all', 7106 => 'active'], $rows);
    }

    public function test_date_filter_uses_inclusive_whole_days(): void
    {
        $this->assertSame('UTC', config('app.timezone'));
        $day = now()->subDays(10)->startOfDay();
        [$before] = $this->freshConversation($day->copy()->subSecond()->toDateTimeString());
        [$start] = $this->freshConversation($day->copy()->toDateTimeString());
        [$end] = $this->freshConversation($day->copy()->endOfDay()->toDateTimeString());
        [$after] = $this->freshConversation($day->copy()->addDay()->toDateTimeString());
        $this->adminWithRole('super-admin');

        $ids = $this->listIds('?'.http_build_query(['from' => $day->toDateString(), 'to' => $day->toDateString()]));

        $this->assertEqualsCanonicalizing([$start, $end], $ids);
        $this->assertNotContains($before, $ids);
        $this->assertNotContains($after, $ids);
    }

    public function test_sorts_oldest_and_last_message(): void
    {
        $this->filterWorld();
        $this->adminWithRole('super-admin');

        $this->assertSame([7106, 7105, 7104, 7103, 7102, 7101], $this->listIds('?sort=oldest'));
        $this->assertSame([7101, 7102, 7103, 7104, 7105, 7106], $this->listIds('?sort=latest'));
        $this->assertSame([7101, 7103, 7104, 7105, 7106], $this->listIds('?sort=last_message'), 'empty conversations have no last message');
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->adminWithRole('super-admin');

        $this->get('/admin/chat-monitoring?status=bogus')->assertSessionHasErrors('status');
        $this->get('/admin/chat-monitoring?sort=random')->assertSessionHasErrors('sort');
        $this->get('/admin/chat-monitoring?from=not-a-date')->assertSessionHasErrors('from');
        $this->get('/admin/chat-monitoring?from='.now()->addDay()->toDateString())->assertSessionHasErrors('from');
        $this->get('/admin/chat-monitoring?'.http_build_query(['from' => now()->subDays(5)->toDateString(), 'to' => now()->subDays(8)->toDateString()]))->assertSessionHasErrors('to');
        $this->get('/admin/chat-monitoring?'.http_build_query(['from' => now()->subDays(400)->toDateString(), 'to' => now()->toDateString()]))->assertSessionHasErrors('to');
        $this->get('/admin/chat-monitoring?search='.str_repeat('a', 101))->assertSessionHasErrors('search');
    }

    public function test_list_query_count_is_constant_for_five_and_twenty_rows_and_never_counts_conversations(): void
    {
        $this->adminWithRole('super-admin');
        $at = now()->subHour();
        $seed = function (int $count) use ($at): void {
            for ($i = 0; $i < $count; $i++) {
                [$conversation, $boy, $girl] = $this->freshConversation($at->copy()->subMinutes(random_int(1, 5000))->toDateTimeString());
                $this->message($conversation, $boy, $girl, 'hi');
                $this->message($conversation, $girl, $boy, 'there');
                $report = $this->report($girl, $boy, $i % 2 === 0 ? 'open' : 'resolved');
                $this->reportedMessage($report, $conversation, null, $boy, 'snap');
                if ($i % 3 === 0) {
                    $this->interaction($boy, $girl, 'block');
                }
            }
        };
        $count = function (): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $rows = count($this->props($this->get('/admin/chat-monitoring'))['conversations']['data']);
            // The deduplicated audit insert is the only legitimate difference between a first and a repeated view.
            $log = array_values(array_filter(DB::getQueryLog(), static fn (array $entry): bool => ! str_starts_with($entry['query'], 'insert into "admin_audit_logs"')));
            DB::disableQueryLog();

            return [$rows, $log];
        };

        $seed(5);
        $count(); // warms the cached stats so both measurements compare the same work
        [$fiveRows, $fiveLog] = $count();
        $seed(15);
        [$twentyRows, $twentyLog] = $count();

        $this->assertSame(5, $fiveRows);
        $this->assertSame(20, $twentyRows);
        $this->assertSame(count($fiveLog), count($twentyLog), 'query count must not grow with the number of rows: '.json_encode(array_column($twentyLog, 'query')));
        foreach ($twentyLog as $entry) {
            $this->assertDoesNotMatchRegularExpression('/count\(\*\) as aggregate from "chat_conversations"/i', $entry['query'], 'no total COUNT on the list path');
        }
    }

    // ---------------------------------------------------------------- stats

    public function test_stats_use_the_india_day_boundary_and_pending_report_rules(): void
    {
        // 2026-12-17 20:00 UTC is 2026-12-18 01:30 IST; the IST day began 2026-12-17 18:30 UTC.
        $this->travelTo(Carbon::parse('2026-12-17 20:00:00', 'UTC'));
        [$a, $aBoy, $aGirl] = $this->freshConversation('2026-12-17 19:00:00');
        [$b, $bBoy, $bGirl] = $this->freshConversation('2026-12-17 19:30:00');
        $this->freshConversation('2026-12-17 10:00:00');
        $this->message($a, $aBoy, $aGirl, 'yesterday in India', '2026-12-17 18:29:59');
        $this->message($a, $aBoy, $aGirl, 'first of the day', '2026-12-17 18:30:00');
        $this->message($b, $bBoy, $bGirl, 'later', '2026-12-17 19:00:00');
        $this->message($b, $bGirl, $bBoy, 'latest', '2026-12-17 19:30:00');
        $this->reportedMessage($this->report($aGirl, $aBoy, 'open'), $a, null, $aBoy, 's');
        $this->reportedMessage($this->report($aGirl, $aBoy, 'under_review'), $a, null, $aBoy, 's');
        $this->reportedMessage($this->report($aGirl, $aBoy, 'resolved'), $a, null, $aBoy, 's');
        $this->reportedMessage($this->report($aGirl, $aBoy, 'dismissed'), $a, null, $aBoy, 's');
        $this->adminWithRole('super-admin');

        $stats = $this->props($this->get('/admin/chat-monitoring'))['stats'];

        $this->assertSame(3, $stats['totalConversations']);
        $this->assertSame(3, $stats['messagesToday']);
        $this->assertSame(2, $stats['activeConversationsToday']);
        $this->assertSame(2, $stats['pendingReportedMessages']);
        $this->assertNotEmpty($stats['generatedAt']);
        $this->assertSame(['activeConversationsToday', 'generatedAt', 'messagesToday', 'pendingReportedMessages', 'totalConversations'], collect($stats)->keys()->sort()->values()->all());
    }

    public function test_stats_are_zero_without_chat_activity_and_a_new_india_day_starts_a_new_count(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 12:00:00', 'UTC'));
        $service = app(ChatMonitoringService::class);
        $this->assertSame(0, $service->stats()['messagesToday']);
        Cache::flush();

        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, 'evening IST', '2026-12-17 11:00:00');
        $this->assertSame(1, $service->stats()['messagesToday']);

        // 18:30 UTC rolls India over to the next day: the old message no longer counts and the cache key changes.
        $this->travelTo(Carbon::parse('2026-12-17 18:30:00', 'UTC'));
        $next = $service->stats();
        $this->assertSame(0, $next['messagesToday']);
        $this->assertSame(0, $next['activeConversationsToday']);
        $this->assertTrue(Cache::has('admin:chat-monitoring:stats:v1:2026-12-18'));
        $this->assertFalse(Cache::has('admin:chat-monitoring:stats:v1:2026-12-17'), 'flushed above; the new day uses its own key');
    }

    public function test_stats_are_cached_as_plain_integers_and_a_timestamp(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 20:00:00', 'UTC'));
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, 'SECRET-CACHE-CHECK', '2026-12-17 19:00:00');
        $service = app(ChatMonitoringService::class);

        $first = $service->stats();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $second = $service->stats();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $log, 'the second call is served from cache without any query');
        $this->assertSame($first, $second);

        $cached = Cache::get('admin:chat-monitoring:stats:v1:2026-12-18');
        $this->assertIsArray($cached);
        foreach (['totalConversations', 'messagesToday', 'activeConversationsToday', 'pendingReportedMessages'] as $key) {
            $this->assertIsInt($cached[$key], $key);
        }
        $this->assertIsString($cached['generatedAt']);
        $this->assertCount(5, $cached);
        $this->assertStringNotContainsString('SECRET-CACHE-CHECK', json_encode($cached));
    }

    // ---------------------------------------------------------------- detail

    public function test_show_exposes_header_moderation_blocks_and_a_validated_anchor(): void
    {
        $boy = $this->member('Detail Boy');
        $girl = $this->member('Detail Girl');
        $conversation = $this->conversation($boy->id, $girl->id, '2026-12-03 10:00:00', createdAt: '2026-11-01 08:00:00');
        $messageId = $this->message($conversation, $boy->id, $girl->id, 'one');
        $this->message($conversation, $girl->id, $boy->id, 'two');
        $report = $this->report($girl->id, $boy->id, 'under_review', 'abuse');
        $this->reportedMessage($report, $conversation, $messageId, $boy->id, 'SNAP');
        $this->reportedMessage($report, $conversation, null, $boy->id, 'GONE');
        $this->interaction($girl->id, $boy->id, 'chat_block');
        $this->adminWithRole('super-admin');

        $props = $this->props($this->get("/admin/chat-monitoring/{$conversation}?message={$messageId}"));

        $this->assertSame($messageId, $props['anchorMessageId']);
        $detail = $props['detail'];
        $this->assertSame($conversation, $detail['conversation']['id']);
        $this->assertSame(2, $detail['conversation']['messageCount']);
        $this->assertSame('blocked_chat', $detail['conversation']['status']);
        $this->assertStringStartsWith('2026-11-01T08:00:00', $detail['conversation']['createdAt']);
        $this->assertStringStartsWith('2026-12-03T10:00:00', $detail['conversation']['lastActivityAt']);
        $this->assertSame('Detail Boy', $detail['participants']['boy']['name']);
        $this->assertSame('Detail Girl', $detail['participants']['girl']['name']);
        $reported = collect($detail['moderation']['reportedMessages']);
        $this->assertCount(2, $reported);
        $this->assertSame([false, true], $reported->pluck('originalAvailable')->all(), 'newest first: the message whose original is gone comes first');
        $this->assertSame('abuse', $reported->first()['category']);
        $this->assertSame('under_review', $reported->first()['reportStatus']);
        $this->assertCount(1, $detail['moderation']['reportsBetween']);
        $this->assertSame([['blockerId' => $girl->id, 'blockedId' => $boy->id, 'scope' => 'chat']], collect($detail['moderation']['blocks'])->map(fn (array $b): array => collect($b)->only(['blockerId', 'blockedId', 'scope'])->all())->all());

        foreach (['abc', '-5', '0', '1.5', str_repeat('9', 30)] as $bad) {
            $this->assertNull($this->props($this->get("/admin/chat-monitoring/{$conversation}?message=".urlencode($bad)))['anchorMessageId'], $bad);
        }
    }

    public function test_show_for_a_missing_or_malformed_conversation_is_not_found(): void
    {
        $this->adminWithRole('super-admin');

        $this->get('/admin/chat-monitoring/999999')->assertNotFound();
        $this->get('/admin/chat-monitoring/abc')->assertNotFound();
    }

    // ---------------------------------------------------------------- report page link

    public function test_report_page_exposes_message_ids_and_the_conversation_permission(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $messageId = $this->message($conversation, $boy, $girl, 'reported line');
        $report = $this->report($girl, $boy);
        $this->reportedMessage($report, $conversation, $messageId, $boy, 'reported line');

        $this->adminWithRole('content-moderator');
        $page = $this->props($this->get("/admin/reports/{$report}"));
        $this->assertSame($messageId, $page['report']['messages'][0]['chatMessageId']);
        $this->assertSame($conversation, $page['report']['messages'][0]['conversationId']);
        $this->assertTrue($page['can']['viewConversation']);

        $this->adminWithPermissions(['dashboard.view', 'reports.review']);
        $page = $this->props($this->get("/admin/reports/{$report}"));
        $this->assertFalse($page['can']['viewConversation']);
        $this->assertSame($messageId, $page['report']['messages'][0]['chatMessageId']);
    }

    // ---------------------------------------------------------------- fix round 1 regressions

    public function test_cursor_paging_walks_forward_and_back_over_forty_five_rows_and_keeps_filters(): void
    {
        $base = Carbon::parse('2026-12-01 12:00:00');
        $ids = [];
        for ($i = 0; $i < 45; $i++) {
            [$ids[]] = $this->freshConversation($base->copy()->subMinutes($i)->toDateTimeString());
        }
        $this->adminWithRole('super-admin');

        $page1 = $this->props($this->get('/admin/chat-monitoring?status=empty'))['conversations'];
        $this->assertSame(array_slice($ids, 0, 20), array_column($page1['data'], 'id'));
        $this->assertNull($page1['prev_cursor']);
        $this->assertStringContainsString('status=empty', (string) $page1['next_page_url'], 'filters survive in the next link');

        $page2 = $this->props($this->get('/admin/chat-monitoring?'.http_build_query(['status' => 'empty', 'cursor' => $page1['next_cursor']])))['conversations'];
        $this->assertSame(array_slice($ids, 20, 20), array_column($page2['data'], 'id'));
        $this->assertNotNull($page2['prev_cursor']);
        $this->assertNotNull($page2['next_cursor']);

        $page3 = $this->props($this->get('/admin/chat-monitoring?'.http_build_query(['status' => 'empty', 'cursor' => $page2['next_cursor']])))['conversations'];
        $this->assertSame(array_slice($ids, 40), array_column($page3['data'], 'id'));
        $this->assertNull($page3['next_cursor']);
        $this->assertNull($page3['next_page_url']);
        $this->assertNotNull($page3['prev_page_url']);

        $back2 = $this->props($this->get('/admin/chat-monitoring?'.http_build_query(['status' => 'empty', 'cursor' => $page3['prev_cursor']])))['conversations'];
        $this->assertSame(array_slice($ids, 20, 20), array_column($back2['data'], 'id'));
        $back1 = $this->props($this->get('/admin/chat-monitoring?'.http_build_query(['status' => 'empty', 'cursor' => $back2['prev_cursor']])))['conversations'];
        $this->assertSame(array_slice($ids, 0, 20), array_column($back1['data'], 'id'));
        $this->assertNull($back1['prev_cursor']);

        // Oldest-first walks the same rows in reverse, also through a cursor request.
        $oldest = $this->props($this->get('/admin/chat-monitoring?sort=oldest'))['conversations'];
        $this->assertSame(array_slice(array_reverse($ids), 0, 20), array_column($oldest['data'], 'id'));
        $oldest2 = $this->props($this->get('/admin/chat-monitoring?'.http_build_query(['sort' => 'oldest', 'cursor' => $oldest['next_cursor']])))['conversations'];
        $this->assertSame(array_slice(array_reverse($ids), 20, 20), array_column($oldest2['data'], 'id'));
    }

    public function test_a_garbage_cursor_never_errors(): void
    {
        $this->freshConversation();
        $this->adminWithRole('super-admin');

        foreach (['garbage', 'not base64 !!', str_repeat('A', 300)] as $cursor) {
            $this->get('/admin/chat-monitoring?'.http_build_query(['cursor' => $cursor]))->assertOk();
        }
    }

    /** A well-formed base64 JSON cursor that lacks the pagination keys ("e30" is "{}") must not crash the page. */
    public function test_a_forged_structureless_cursor_never_errors(): void
    {
        $this->freshConversation();
        $this->adminWithRole('super-admin');

        foreach ([base64_encode('{}'), base64_encode('{"updated_at":"2026-01-01 00:00:00"}'), base64_encode('[]')] as $cursor) {
            $this->get('/admin/chat-monitoring?'.http_build_query(['cursor' => rtrim($cursor, '=')]))->assertOk();
        }
    }

    public function test_metadata_only_admin_gets_restricted_moderation_with_no_report_or_block_identity_anywhere(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $messageId = $this->message($conversation, $boy, $girl, 'SECRET-LINE');
        $report = $this->report($girl, $boy, 'open', 'harassment');
        $this->reportedMessage($report, $conversation, $messageId, $boy, 'SECRET-SNAPSHOT');
        $this->interaction($girl, $boy, 'block');

        $forbidden = ['reportId', 'category', 'reporterId', 'reportedId', 'blockerId', 'blockedId', 'snapshot', 'chatMessageId'];

        foreach ([fn () => $this->adminWithPermissions(['conversations.view']), fn () => $this->adminWithRole('customer-support')] as $login) {
            $login();

            $show = $this->get("/admin/chat-monitoring/{$conversation}");
            $props = $this->props($show);
            $this->assertTrue($props['detail']['moderation']['restricted']);
            $this->assertSame(['reportedMessages' => 1, 'reportsBetween' => 1], $props['detail']['moderation']['reportSummary']);
            $this->assertSame([], $props['detail']['moderation']['reportedMessages']);
            $this->assertSame([], $props['detail']['moderation']['reportsBetween']);
            $this->assertCount(1, $props['detail']['moderation']['blocks']);
            $this->assertSame(['scope', 'since'], array_keys($props['detail']['moderation']['blocks'][0]));
            $this->assertSame('all', $props['detail']['moderation']['blocks'][0]['scope']);
            $this->assertSame([], $this->keysFound($props, $forbidden), 'detail props leak report or block identity');
            $show->assertDontSee('harassment', false)->assertDontSee('SECRET-SNAPSHOT', false)->assertDontSee('SECRET-LINE', false);

            $index = $this->get('/admin/chat-monitoring');
            $this->assertSame([], $this->keysFound($this->props($index), $forbidden), 'index props leak report or block identity');
            $index->assertDontSee('harassment', false)->assertDontSee('SECRET-LINE', false);
        }
    }

    public function test_reporter_and_reported_ids_stay_hidden_even_for_report_reviewers_and_super_admin(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->report($girl, $boy);

        foreach (['content-moderator', 'super-admin'] as $role) {
            $this->adminWithRole($role);
            $between = $this->props($this->get("/admin/chat-monitoring/{$conversation}"))['detail']['moderation']['reportsBetween'];
            $this->assertCount(1, $between, $role);
            $this->assertNull($between[0]['reporterId'], $role);
            $this->assertNull($between[0]['reportedId'], $role);
        }
    }

    public function test_stale_mfa_gives_a_null_snapshot_and_a_locked_flag_while_fresh_or_unprivileged_sessions_differ(): void
    {
        config(['admin.mfa.enforced' => true]);
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->reportedMessage($this->report($girl, $boy), $conversation, null, $boy, 'STALE-SNAPSHOT');
        $admin = $this->makeAdmin('super-admin');
        $admin->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32)])->save();
        app(AdminMfaService::class)->confirmEnrolment($admin);
        $admin = $admin->fresh();

        $this->verifiedSession($admin, 11 * 60);
        $stale = $this->get("/admin/chat-monitoring/{$conversation}");
        $stale->assertDontSee('STALE-SNAPSHOT', false);
        $props = $this->props($stale);
        $this->assertTrue($props['contentLocked']);
        $this->assertNotNull($props['confirmUrl']);
        $this->assertCount(1, $props['detail']['moderation']['reportedMessages']);
        $this->assertNull($props['detail']['moderation']['reportedMessages'][0]['snapshot']);

        $this->verifiedSession($admin, 60);
        $fresh = $this->props($this->get("/admin/chat-monitoring/{$conversation}"));
        $this->assertFalse($fresh['contentLocked']);
        $this->assertNull($fresh['confirmUrl']);
        $this->assertSame('STALE-SNAPSHOT', $fresh['detail']['moderation']['reportedMessages'][0]['snapshot']);

        config(['admin.mfa.enforced' => false]);
        // Without the evidence permission the page is not "locked" (there is nothing to unlock) and the snapshot stays null.
        $this->adminWithPermissions(['conversations.view', 'reports.review']);
        $plain = $this->props($this->get("/admin/chat-monitoring/{$conversation}"));
        $this->assertFalse($plain['contentLocked']);
        $this->assertNull($plain['confirmUrl']);
        $this->assertNull($plain['detail']['moderation']['reportedMessages'][0]['snapshot']);
    }

    public function test_each_throttle_bucket_is_separate(): void
    {
        [$conversation, $boy, $girl] = $this->freshConversation();
        $this->message($conversation, $boy, $girl, 'hello');
        $this->adminWithRole('super-admin');

        for ($i = 0; $i < 30; $i++) {
            $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=hello")->assertOk();
        }
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages/search?q=hello")->assertStatus(429);

        $this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertOk();
        $this->get('/admin/chat-monitoring')->assertOk();
        $this->get("/admin/chat-monitoring/{$conversation}")->assertOk();

        // And the page bucket (index + show share one) does not starve messages or search keys.
        for ($i = 0; $i < 58; $i++) {
            $this->get('/admin/chat-monitoring')->assertOk();
        }
        $this->get('/admin/chat-monitoring')->assertStatus(429);
        $this->get("/admin/chat-monitoring/{$conversation}")->assertStatus(429);
        $this->getJson("/admin/chat-monitoring/{$conversation}/messages")->assertOk();
    }

    public function test_chat_monitoring_ui_never_imports_the_spotlight_components(): void
    {
        $roots = [base_path('resources/js/components/admin/chat-monitoring'), base_path('resources/js/pages/Admin/ChatMonitoring')];
        $files = [];
        foreach ($roots as $root) {
            $this->assertDirectoryExists($root);
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $files[] = $file->getPathname();
            }
        }
        $this->assertNotEmpty($files);
        foreach ($files as $path) {
            $this->assertStringNotContainsStringIgnoringCase('spotlight', (string) file_get_contents($path), $path);
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $needles
     * @return list<string>
     */
    private function keysFound(array $data, array $needles): array
    {
        $found = [];
        $walk = function (array $node) use (&$walk, &$found, $needles): void {
            foreach ($node as $key => $value) {
                if (is_string($key) && in_array($key, $needles, true)) {
                    $found[] = $key;
                }
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($data);

        return array_values(array_unique($found));
    }

    private function verifiedSession(AdminUser $admin, int $secondsAgo): void
    {
        $fresh = $admin->fresh();
        $this->actingAsAdmin($fresh)->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => time() - $secondsAgo,
            AdminMfaService::SESSION_EPOCH => AdminMfaService::epochOf($fresh),
            AdminMfaService::SESSION_LOGIN_EPOCH => AdminMfaService::epochOf($fresh),
        ]);
    }
}
