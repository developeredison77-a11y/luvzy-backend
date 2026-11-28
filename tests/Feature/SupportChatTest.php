<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\AdminContactRequestsUpdated;
use App\Events\MemberPageUpdated;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Services\Support\SupportChatService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Contact us: member API (own requests only, team shown as "LUVZY Support") and the admin Contact Requests module. */
final class SupportChatTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_PASSWORD = 'correct-horse-battery-staple';

    private const VALID_MESSAGE = 'My coins are missing since yesterday.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        // Throttles are per user/IP and persist in the cache between tests of a process.
        RateLimiter::clear('support-request');
        RateLimiter::clear('support-send');
    }

    // ---------------------------------------------------------------- member API: auth and validation

    public function test_guests_get_401_on_every_member_route(): void
    {
        $this->getJson('/api/v1/support/requests')->assertUnauthorized();
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Coins', 'message' => self::VALID_MESSAGE])->assertUnauthorized();
        $this->getJson('/api/v1/support/requests/SR-ABCDEFGH')->assertUnauthorized();
        $this->postJson('/api/v1/support/requests/SR-ABCDEFGH/messages', ['body' => 'hi'])->assertUnauthorized();
        $this->patchJson('/api/v1/support/requests/SR-ABCDEFGH/read')->assertUnauthorized();
        $this->assertSame(0, SupportConversation::query()->count());
    }

    public function test_a_member_with_no_requests_gets_an_empty_list(): void
    {
        Sanctum::actingAs($this->member());

        $this->getJson('/api/v1/support/requests')->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_creating_a_request_stores_subject_and_first_message_and_returns_the_thread(): void
    {
        $member = $this->member();
        Sanctum::actingAs($member);

        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Missing coins', 'message' => self::VALID_MESSAGE])->assertCreated()
            ->assertJsonPath('data.subject', 'Missing coins')->assertJsonPath('data.status', 'open')
            ->assertJsonCount(1, 'data.messages')->assertJsonPath('data.messages.0.body', self::VALID_MESSAGE)
            ->assertJsonPath('data.messages.0.mine', true)->assertJsonPath('data.messages.0.sender', 'you');

        $request = SupportConversation::query()->where('user_id', $member->id)->firstOrFail();
        $this->assertSame('Missing coins', $request->subject);
        $this->assertNotNull($request->last_message_at);

        $this->getJson('/api/v1/support/requests')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject', 'Missing coins')->assertJsonPath('data.0.replied', false)
            ->assertJsonPath('data.0.unread_count', 0)->assertJsonPath('data.0.last_message', self::VALID_MESSAGE);
    }

    public function test_subject_and_message_are_required(): void
    {
        Sanctum::actingAs($this->member());

        $this->postJson('/api/v1/support/requests', [])->assertUnprocessable()->assertJsonValidationErrors(['subject', 'message'])
            ->assertJsonPath('errors.subject.0', 'Enter a subject.')->assertJsonPath('errors.message.0', 'Enter your message.');
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Coins'])->assertUnprocessable()->assertJsonValidationErrors(['message'])->assertJsonMissingValidationErrors(['subject']);
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'message' => self::VALID_MESSAGE])->assertUnprocessable()->assertJsonValidationErrors(['subject'])->assertJsonMissingValidationErrors(['message']);
        $this->assertSame(0, SupportConversation::query()->count());
    }

    public function test_subject_and_message_length_limits(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Sanctum::actingAs($this->member());

        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'ab', 'message' => self::VALID_MESSAGE])->assertUnprocessable()->assertJsonValidationErrors(['subject']);
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => str_repeat('a', 121), 'message' => self::VALID_MESSAGE])->assertUnprocessable()->assertJsonValidationErrors(['subject']);
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Coins', 'message' => 'too short'])->assertUnprocessable()->assertJsonValidationErrors(['message']);
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Coins', 'message' => str_repeat('m', 2001)])->assertUnprocessable()->assertJsonValidationErrors(['message']);
        $this->assertSame(0, SupportConversation::query()->count());

        // The limits themselves are accepted.
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'abc', 'message' => str_repeat('m', 10)])->assertCreated();
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => str_repeat('s', 120), 'message' => str_repeat('m', 2000)])->assertCreated();
    }

    public function test_whitespace_only_and_control_character_only_values_are_rejected(): void
    {
        Sanctum::actingAs($this->member());

        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => "   \n\t  ", 'message' => '          '])->assertUnprocessable()->assertJsonValidationErrors(['subject', 'message']);
        // Not blank to the HTTP layer, blank (or too short) once cleaned by the service.
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => "\u{0007}\u{0008}\u{0007}", 'message' => self::VALID_MESSAGE])->assertUnprocessable()->assertJsonValidationErrors(['subject']);
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Coins', 'message' => str_repeat("\u{0007}", 12)])->assertUnprocessable()->assertJsonValidationErrors(['message']);
        // Ten visible characters padded to length with control characters still fail the 10-character minimum.
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Coins', 'message' => "ab\u{0007}\u{0007}\u{0007}\u{0007}\u{0007}\u{0007}\u{0007}\u{0007}\u{0007}\u{0007}"])->assertUnprocessable()->assertJsonValidationErrors(['message']);
        $this->assertSame(0, SupportConversation::query()->count());
    }

    public function test_a_subject_is_collapsed_to_one_line(): void
    {
        $member = $this->member();
        Sanctum::actingAs($member);

        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => "Missing\r\n\n coins\t\tagain  ", 'message' => self::VALID_MESSAGE])->assertCreated()
            ->assertJsonPath('data.subject', 'Missing coins again');
        $this->assertSame('Missing coins again', SupportConversation::query()->where('user_id', $member->id)->value('subject'));
    }

    public function test_control_characters_are_stripped_but_line_breaks_and_emoji_with_zwj_are_kept(): void
    {
        $member = $this->member();
        Sanctum::actingAs($member);
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";

        $this->postJson('/api/v1/support/requests', [
            'topic' => 'coins',
            'subject' => "Help \u{0007}me {$family}",
            'message' => "Hello\u{0000}\u{0007} team,\nline two {$family}\n\tindented",
        ])->assertCreated()
            ->assertJsonPath('data.subject', "Help me {$family}")
            ->assertJsonPath('data.messages.0.body', "Hello team,\nline two {$family}\n\tindented");

        $stored = SupportMessage::query()->firstOrFail();
        $this->assertStringContainsString($family, $stored->body);
        $this->assertStringNotContainsString("\u{0007}", $stored->body);
        $this->assertStringNotContainsString("\u{0000}", $stored->body);
    }

    public function test_html_is_stored_as_plain_text_not_interpreted(): void
    {
        Sanctum::actingAs($this->member());

        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => '<b>Bold</b> subject', 'message' => '<script>alert(1)</script> hello'])->assertCreated()
            ->assertJsonPath('data.subject', '<b>Bold</b> subject');
    }

    public function test_sending_a_message_validates_body(): void
    {
        $member = $this->member();
        Sanctum::actingAs($member);
        $id = $this->createRequestFor($member)->reference;

        $this->postJson("/api/v1/support/requests/{$id}/messages", [])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->postJson("/api/v1/support/requests/{$id}/messages", ['body' => '   '])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->postJson("/api/v1/support/requests/{$id}/messages", ['body' => "\u{0007}\u{0007}"])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->postJson("/api/v1/support/requests/{$id}/messages", ['body' => str_repeat('x', 2001)])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->assertSame(1, SupportMessage::query()->count());

        $this->postJson("/api/v1/support/requests/{$id}/messages", ['body' => 'One more detail'])->assertCreated()
            ->assertJsonPath('data.body', 'One more detail')->assertJsonPath('data.mine', true);
        $this->assertSame(2, SupportMessage::query()->count());
    }

    // ---------------------------------------------------------------- member API: isolation and caps

    public function test_a_member_cannot_reach_another_members_request(): void
    {
        $alice = $this->member('Alice Secret');
        $bob = $this->member('Bob Other');
        $aliceRequest = $this->createRequestFor($alice, 'Alice private');
        $messages = SupportMessage::query()->count();

        Sanctum::actingAs($bob);
        $this->getJson('/api/v1/support/requests')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/support/requests/{$aliceRequest->reference}")->assertNotFound();
        $this->postJson("/api/v1/support/requests/{$aliceRequest->reference}/messages", ['body' => 'intruder'])->assertNotFound();
        $this->patchJson("/api/v1/support/requests/{$aliceRequest->reference}/read")->assertNotFound();
        $this->getJson('/api/v1/support/requests/SR-ZZZZZZZZ')->assertNotFound();

        $this->assertSame($messages, SupportMessage::query()->count());
        $this->assertSame('open', $aliceRequest->fresh()->status);
    }

    public function test_a_member_can_have_several_requests_each_with_its_own_thread(): void
    {
        $member = $this->member();
        Sanctum::actingAs($member);

        $first = $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'First topic', 'message' => 'first message body'])->assertCreated()->json('data.reference');
        $second = $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Second topic', 'message' => 'second message body'])->assertCreated()->json('data.reference');
        $this->assertNotSame($first, $second);

        $list = $this->getJson('/api/v1/support/requests')->assertOk()->assertJsonCount(2, 'data')->json('data');
        $this->assertEqualsCanonicalizing([$first, $second], array_column($list, 'reference'));
        $this->getJson("/api/v1/support/requests/{$first}")->assertOk()->assertJsonPath('data.subject', 'First topic')->assertJsonCount(1, 'data.messages');
        $this->getJson("/api/v1/support/requests/{$second}")->assertOk()->assertJsonPath('data.subject', 'Second topic')->assertJsonPath('data.messages.0.body', 'second message body');
    }

    public function test_a_member_may_have_five_open_requests_and_the_sixth_is_refused_until_one_is_resolved(): void
    {
        $member = $this->member();
        Sanctum::actingAs($member);
        for ($i = 1; $i <= 5; $i++) {
            $this->createRequestFor($member, "Topic number {$i}");
        }

        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Sixth topic', 'message' => self::VALID_MESSAGE])
            ->assertUnprocessable()->assertJsonValidationErrors(['subject']);
        $this->assertSame(5, SupportConversation::query()->where('user_id', $member->id)->count());

        // Another member is not affected by the cap.
        Sanctum::actingAs($this->member('Other'));
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Other topic', 'message' => self::VALID_MESSAGE])->assertCreated();

        // Resolving one frees a slot.
        SupportConversation::query()->where('user_id', $member->id)->orderBy('id')->firstOrFail()->update(['status' => 'resolved']);
        Sanctum::actingAs($member);
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Sixth topic', 'message' => self::VALID_MESSAGE])->assertCreated();
        $this->assertSame(6, SupportConversation::query()->where('user_id', $member->id)->count());
    }

    public function test_a_member_is_stopped_after_ten_unanswered_messages_until_the_team_replies(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // the per-minute throttle has its own test
        $member = $this->member();
        $admin = $this->adminWithRole('customer-support');
        Sanctum::actingAs($member);
        $request = $this->createRequestFor($member); // message 1 of 10
        $url = "/api/v1/support/requests/{$request->reference}/messages";
        for ($i = 2; $i <= 10; $i++) {
            $this->postJson($url, ['body' => "More detail {$i}"])->assertCreated();
        }

        $this->postJson($url, ['body' => 'Eleventh'])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->assertSame(10, SupportMessage::query()->count());

        app(SupportChatService::class)->reply($admin, $request, 'We are on it');
        Sanctum::actingAs($member);
        $this->postJson($url, ['body' => 'Thanks'])->assertCreated();
    }

    public function test_creating_requests_is_throttled_to_five_a_minute(): void
    {
        Sanctum::actingAs($this->member());

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'x', 'message' => 'short'])->assertUnprocessable();
        }
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Coins', 'message' => self::VALID_MESSAGE])->assertStatus(429);
        $this->assertSame(0, SupportConversation::query()->count());
    }

    public function test_a_member_message_reopens_a_resolved_request(): void
    {
        $member = $this->member();
        $admin = $this->adminWithRole('customer-support');
        Sanctum::actingAs($member);
        $request = $this->createRequestFor($member);
        app(SupportChatService::class)->setStatus($admin, $request, SupportConversation::RESOLVED);
        $this->assertSame('resolved', $request->fresh()->status);
        $this->assertNotNull($request->fresh()->resolved_at);

        Sanctum::actingAs($member);
        $this->postJson("/api/v1/support/requests/{$request->reference}/messages", ['body' => 'It happened again'])->assertCreated();

        $fresh = $request->fresh();
        $this->assertSame('open', $fresh->status);
        $this->assertNull($fresh->resolved_at);
        $this->assertNull($fresh->resolved_by_admin_id);
    }

    public function test_the_admin_name_never_appears_in_the_member_api(): void
    {
        $member = $this->member();
        $request = $this->createRequestFor($member);
        $admin = $this->adminWithRole('customer-support', ['name' => 'Rahul Hidden-Admin', 'email' => 'rahul-hidden@example.test']);
        app(SupportChatService::class)->reply($admin, $request, 'Hello from the team');

        Sanctum::actingAs($member);
        $thread = $this->getJson("/api/v1/support/requests/{$request->reference}")->assertOk()
            ->assertJsonPath('data.messages.1.sender', 'LUVZY Support')->assertJsonPath('data.messages.1.mine', false)->getContent();
        $list = $this->getJson('/api/v1/support/requests')->assertOk()->assertJsonPath('data.0.replied', true)->getContent();

        foreach ([$thread, $list] as $body) {
            $this->assertStringNotContainsString('Rahul', $body);
            $this->assertStringNotContainsString('rahul-hidden', $body);
            $this->assertStringNotContainsString('admin_user_id', $body);
        }
    }

    // ---------------------------------------------------------------- reply, notification, read

    public function test_an_admin_reply_notifies_the_member_with_a_link_to_the_request_and_audits_without_the_body(): void
    {
        $member = $this->member();
        $request = $this->createRequestFor($member, 'Missing coins');
        $admin = $this->adminWithRole('customer-support', ['name' => 'Rahul Admin']);
        $this->login($admin);
        $secretBody = 'We refunded order ORDER-SECRET-4242 for you';

        $this->post("/admin/contact-requests/{$request->id}/messages", ['body' => $secretBody])->assertRedirect()->assertSessionHas('success', 'Reply sent.');

        $message = SupportMessage::query()->where('sender_type', SupportMessage::FROM_TEAM)->firstOrFail();
        $this->assertSame($secretBody, $message->body);
        $this->assertSame($admin->id, $message->admin_user_id);
        $this->assertSame(0, SupportMessage::query()->where('sender_type', 'member')->whereNull('read_at')->count());

        $notification = DB::table('user_notifications')->where('user_id', $member->id)->where('type', 'support.reply')->first();
        $this->assertNotNull($notification);
        $this->assertSame('LUVZY Support replied', $notification->title);
        $this->assertSame(['path' => '/contact-us/'.$request->reference, 'request_reference' => $request->reference], json_decode($notification->data, true));
        $this->assertStringNotContainsString('ORDER-SECRET-4242', $notification->message);
        $this->assertStringNotContainsString('Rahul', $notification->title.$notification->message.$notification->data);

        $audit = DB::table('admin_audit_logs')->where('action', 'support.reply')->first();
        $this->assertNotNull($audit);
        $this->assertSame($admin->id, (int) $audit->admin_user_id);
        $this->assertSame((string) $request->id, $audit->subject_id);
        $this->assertSame(['reply_id' => $message->id], json_decode((string) $audit->after_values, true));
        $this->assertStringNotContainsString('ORDER-SECRET-4242', json_encode($audit));
        $this->assertStringNotContainsString('refunded', json_encode($audit));
    }

    public function test_marking_read_marks_the_reply_notification_read_so_the_next_reply_notifies_again(): void
    {
        $member = $this->member();
        $request = $this->createRequestFor($member);
        $admin = $this->adminWithRole('customer-support');
        $service = app(SupportChatService::class);
        $countNotifications = fn (): int => DB::table('user_notifications')->where('user_id', $member->id)->where('type', 'support.reply')->count();

        $service->reply($admin, $request, 'Reply one');
        // While the first is unread, a second reply does not stack another notification.
        $service->reply($admin, $request, 'Reply two');
        $this->assertSame(1, $countNotifications());
        $this->assertNull(DB::table('user_notifications')->where('user_id', $member->id)->where('type', 'support.reply')->value('read_at'));

        Sanctum::actingAs($member);
        $this->patchJson("/api/v1/support/requests/{$request->reference}/read")->assertOk()->assertJsonPath('read_count', 2);
        $this->assertNotNull(DB::table('user_notifications')->where('user_id', $member->id)->where('type', 'support.reply')->value('read_at'));
        $this->getJson("/api/v1/support/requests/{$request->reference}")->assertJsonPath('data.unread_count', 0);

        $service->reply($admin, $request, 'Reply three');
        $this->assertSame(2, $countNotifications());

        // Reading again with nothing new changes nothing.
        Sanctum::actingAs($member);
        $this->patchJson("/api/v1/support/requests/{$request->reference}/read")->assertOk()->assertJsonPath('read_count', 1);
        $this->patchJson("/api/v1/support/requests/{$request->reference}/read")->assertOk()->assertJsonPath('read_count', 0);
    }

    public function test_the_member_list_shows_unread_counts_per_request(): void
    {
        $member = $this->member();
        $admin = $this->adminWithRole('customer-support');
        $one = $this->createRequestFor($member, 'Topic one');
        $two = $this->createRequestFor($member, 'Topic two');
        app(SupportChatService::class)->reply($admin, $one, 'answer');

        Sanctum::actingAs($member);
        $rows = collect($this->getJson('/api/v1/support/requests')->assertOk()->json('data'))->keyBy('reference');
        $this->assertSame(1, $rows[$one->reference]['unread_count']);
        $this->assertTrue($rows[$one->reference]['replied']);
        $this->assertSame(0, $rows[$two->reference]['unread_count']);
        $this->assertFalse($rows[$two->reference]['replied']);
    }

    // ---------------------------------------------------------------- realtime events

    public function test_admin_contact_requests_updated_is_dispatched_on_member_create_send_and_read(): void
    {
        $member = $this->member();
        $admin = $this->adminWithRole('customer-support');
        Sanctum::actingAs($member);
        Event::fake([AdminContactRequestsUpdated::class]);

        $reference = $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Coins', 'message' => self::VALID_MESSAGE])->assertCreated()->json('data.reference');
        $id = SupportConversation::query()->where('reference', $reference)->value('id');
        Event::assertDispatchedTimes(AdminContactRequestsUpdated::class, 1);
        Event::assertDispatched(AdminContactRequestsUpdated::class, fn (AdminContactRequestsUpdated $e): bool => $e->requestId === $id);

        $this->postJson("/api/v1/support/requests/{$reference}/messages", ['body' => 'More info'])->assertCreated();
        Event::assertDispatchedTimes(AdminContactRequestsUpdated::class, 2);

        // Nothing unread: no event. After a team reply there is something to read, so the team's "Seen" updates.
        $this->patchJson("/api/v1/support/requests/{$reference}/read")->assertOk();
        Event::assertDispatchedTimes(AdminContactRequestsUpdated::class, 2);
        app(SupportChatService::class)->reply($admin, SupportConversation::query()->findOrFail($id), 'Answer');
        Event::assertDispatchedTimes(AdminContactRequestsUpdated::class, 3);
        Sanctum::actingAs($member);
        $this->patchJson("/api/v1/support/requests/{$reference}/read")->assertOk()->assertJsonPath('read_count', 1);
        Event::assertDispatchedTimes(AdminContactRequestsUpdated::class, 4);
    }

    public function test_the_event_broadcasts_on_the_admin_channel_with_only_the_request_id(): void
    {
        $event = new AdminContactRequestsUpdated(42);

        $this->assertSame(['private-Admin.ContactRequests'], array_map(fn ($channel): string => $channel->name, $event->broadcastOn()));
        $this->assertSame('contact-requests.updated', $event->broadcastAs());
        $this->assertSame(['request_id' => 42], $event->broadcastWith());
    }

    public function test_member_and_team_actions_announce_the_support_resource_to_the_member(): void
    {
        $member = $this->member();
        $request = $this->createRequestFor($member);
        $admin = $this->adminWithRole('customer-support');
        $this->login($admin);
        Event::fake([MemberPageUpdated::class]);

        $this->post("/admin/contact-requests/{$request->id}/messages", ['body' => 'Reply'])->assertRedirect();
        $this->patch("/admin/contact-requests/{$request->id}/status", ['status' => 'resolved'])->assertRedirect();

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $member->id && $e->resources === ['support']);
    }

    // ---------------------------------------------------------------- admin module

    public function test_support_manage_is_held_only_by_super_admin_and_customer_support(): void
    {
        $holders = AdminRole::query()->whereHas('permissions', fn ($q) => $q->where('slug', 'support.manage'))->pluck('slug')->sort()->values()->all();

        $this->assertSame(['customer-support', 'super-admin'], $holders);
        $this->assertDatabaseHas('admin_permissions', ['slug' => 'support.manage', 'name' => 'Manage contact requests', 'module' => 'support']);
    }

    public function test_every_admin_route_needs_support_manage(): void
    {
        $request = $this->createRequestFor($this->member());
        $this->login($this->adminWithRole('operations-admin'));

        $this->get('/admin/contact-requests')->assertForbidden();
        $this->get("/admin/contact-requests/{$request->id}")->assertForbidden();
        $this->post("/admin/contact-requests/{$request->id}/messages", ['body' => 'nope'])->assertForbidden();
        $this->patch("/admin/contact-requests/{$request->id}/status", ['status' => 'resolved'])->assertForbidden();

        $this->assertSame(0, SupportMessage::query()->where('sender_type', SupportMessage::FROM_TEAM)->count());
        $this->assertSame('open', $request->fresh()->status);
        // Reading it was refused too: the member's message is still unread.
        $this->assertSame(1, SupportMessage::query()->whereNull('read_at')->count());
    }

    public function test_guests_are_redirected_to_the_admin_login(): void
    {
        $this->get('/admin/contact-requests')->assertRedirect('/admin/login');
        $this->post('/admin/contact-requests/1/messages', ['body' => 'x'])->assertRedirect('/admin/login');
    }

    public function test_the_admin_list_shows_the_member_name_and_filters_and_searches(): void
    {
        $alice = $this->member('Alice Open');
        $bob = $this->member('Bob Resolved');
        $aliceRequest = $this->createRequestFor($alice, 'Coins vanished');
        $bobRequest = $this->createRequestFor($bob, 'Withdrawal question');
        $bobRequest->update(['status' => 'resolved']);
        $this->login($this->adminWithRole('customer-support'));

        $this->get('/admin/contact-requests')->assertOk()->assertInertia(fn ($page) => $page->component('Admin/ContactRequests/Index')
            ->has('requests.data', 1)->where('requests.data.0.memberName', 'Alice Open')->where('requests.data.0.memberId', $alice->id)
            ->where('requests.data.0.subject', 'Coins vanished')->where('requests.data.0.unreadCount', 1)
            ->where('requests.data.0.lastFromTeam', false)->where('filters.status', 'open')->where('can.viewMember', true));
        $this->get('/admin/contact-requests?status=resolved')->assertOk()->assertInertia(fn ($page) => $page->has('requests.data', 1)->where('requests.data.0.memberName', 'Bob Resolved'));
        $this->get('/admin/contact-requests?status=all')->assertOk()->assertInertia(fn ($page) => $page->has('requests.data', 2));
        // Search by member name, by id and by subject.
        $this->get('/admin/contact-requests?status=all&search=bob')->assertOk()->assertInertia(fn ($page) => $page->has('requests.data', 1)->where('requests.data.0.id', $bobRequest->id));
        $this->get('/admin/contact-requests?status=all&search='.$alice->id)->assertOk()->assertInertia(fn ($page) => $page->has('requests.data', 1)->where('requests.data.0.id', $aliceRequest->id));
        $this->get('/admin/contact-requests?status=all&search=withdrawal')->assertOk()->assertInertia(fn ($page) => $page->has('requests.data', 1)->where('requests.data.0.memberName', 'Bob Resolved'));
        $this->get('/admin/contact-requests?status=all&search=vanished')->assertOk()->assertInertia(fn ($page) => $page->has('requests.data', 1)->where('requests.data.0.memberName', 'Alice Open'));
        // Unknown status falls back to open; a LIKE wildcard is matched literally.
        $this->get('/admin/contact-requests?status=bogus&search=%25')->assertOk()->assertInertia(fn ($page) => $page->where('filters.status', 'open')->has('requests.data', 0));
    }

    public function test_the_member_link_flag_follows_users_view(): void
    {
        $this->createRequestFor($this->member());
        $this->login($this->adminWithPermissions(['dashboard.view', 'support.manage']));

        $this->get('/admin/contact-requests')->assertOk()->assertInertia(fn ($page) => $page->where('can.viewMember', false));
    }

    public function test_opening_a_request_shows_it_and_marks_the_members_messages_read(): void
    {
        $member = $this->member('Carol Member');
        $request = $this->createRequestFor($member);
        app(SupportChatService::class)->sendFromMember($member, $request, 'second message');
        $this->login($this->adminWithRole('customer-support'));
        Event::fake([MemberPageUpdated::class]);

        $this->get("/admin/contact-requests/{$request->id}")->assertOk()->assertInertia(fn ($page) => $page->component('Admin/ContactRequests/Show')
            ->where('request.member.name', 'Carol Member')->where('request.subject', 'Missing coins')->has('request.messages', 2)
            ->where('request.messages.0.fromTeam', false)->where('request.messages.0.body', self::VALID_MESSAGE)
            ->where('can.viewMember', true)->where('can.manageHostPlan', false));

        $this->assertSame(0, SupportMessage::query()->whereNull('read_at')->count());
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $member->id && $e->resources === ['support']);

        // The member sees the "Seen" state.
        Sanctum::actingAs($member);
        $this->getJson("/api/v1/support/requests/{$request->reference}")->assertJsonPath('data.messages.0.read_at', fn ($v): bool => is_string($v));
    }

    public function test_the_host_plan_block_is_only_for_girls_and_manage_flag_needs_users_update(): void
    {
        $boyRequest = $this->createRequestFor($this->member('A Boy', 'boy'));
        $girlRequest = $this->createRequestFor($this->member('A Girl', 'girl'));
        $this->login($this->adminWithRole('super-admin'));

        $this->get("/admin/contact-requests/{$boyRequest->id}")->assertOk()->assertInertia(fn ($page) => $page->where('request.member.hostPlan', null)->where('can.manageHostPlan', true));
        $this->get("/admin/contact-requests/{$girlRequest->id}")->assertOk()->assertInertia(fn ($page) => $page->where('request.member.role', 'girl')
            ->has('request.member.hostPlan', fn ($plan) => $plan->hasAll(['id', 'name', 'isPaidHost', 'selectedAt', 'nextChangeAt', 'intervalDays', 'options'])));
    }

    public function test_unknown_or_non_numeric_requests_are_404_for_admins(): void
    {
        $this->login($this->adminWithRole('customer-support'));

        $this->get('/admin/contact-requests/99999')->assertNotFound();
        $this->get('/admin/contact-requests/abc')->assertNotFound();
        $this->post('/admin/contact-requests/99999/messages', ['body' => 'x'])->assertNotFound();
        $this->patch('/admin/contact-requests/99999/status', ['status' => 'resolved'])->assertNotFound();
    }

    public function test_an_admin_can_resolve_and_reopen_with_audit(): void
    {
        $request = $this->createRequestFor($this->member());
        $admin = $this->adminWithRole('customer-support');
        $this->login($admin);

        $this->patch("/admin/contact-requests/{$request->id}/status", ['status' => 'resolved'])->assertRedirect()->assertSessionHas('success', 'Request marked as resolved.');
        $this->assertSame('resolved', $request->fresh()->status);
        $this->assertSame($admin->id, $request->fresh()->resolved_by_admin_id);
        $this->patch("/admin/contact-requests/{$request->id}/status", ['status' => 'open'])->assertRedirect()->assertSessionHas('success', 'Request reopened.');
        $this->assertSame('open', $request->fresh()->status);
        $this->patch("/admin/contact-requests/{$request->id}/status", ['status' => 'bogus'])->assertSessionHasErrors('status');
        $this->assertSame(2, DB::table('admin_audit_logs')->where('action', 'support.status')->count());
    }

    public function test_an_admin_reply_validates_its_body(): void
    {
        $request = $this->createRequestFor($this->member());
        $this->login($this->adminWithRole('customer-support'));

        $this->post("/admin/contact-requests/{$request->id}/messages", ['body' => ''])->assertSessionHasErrors('body');
        $this->post("/admin/contact-requests/{$request->id}/messages", ['body' => str_repeat('x', 2001)])->assertSessionHasErrors('body');
        $this->assertSame(0, SupportMessage::query()->where('sender_type', SupportMessage::FROM_TEAM)->count());
    }

    // ---------------------------------------------------------------- admin broadcasting auth

    public function test_admin_channel_authorisation_follows_support_manage(): void
    {
        $this->useSignedBroadcaster();
        $channel = 'private-Admin.ContactRequests';
        $payload = ['socket_id' => '1234.5678', 'channel_name' => $channel];

        // A guest is refused (auth:admin redirects HTML requests, 401 for JSON).
        $this->postJson('/admin/broadcasting/auth', $payload)->assertUnauthorized();

        $this->login($this->adminWithRole('operations-admin'));
        $this->postJson('/admin/broadcasting/auth', $payload)->assertForbidden();

        $support = $this->adminWithRole('customer-support');
        $this->login($support);
        $response = $this->postJson('/admin/broadcasting/auth', $payload)->assertOk();
        $this->assertStringStartsWith('test-key:', (string) $response->json('auth'));

        // An admin can never open a member's channel, not even the one whose id equals the admin's own id.
        $this->postJson('/admin/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-App.Models.User.'.$support->id])->assertForbidden();
        $this->postJson('/admin/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-App.Members.girl'])->assertForbidden();
    }

    public function test_member_channels_reject_an_admin_user_even_with_a_matching_id(): void
    {
        $this->useSignedBroadcaster();
        $support = $this->adminWithRole('customer-support');
        $channels = app(Broadcaster::class)->getChannels();
        $userChannel = $channels['App.Models.User.{id}'];
        $roleChannel = $channels['App.Members.{role}'];

        $this->assertFalse($userChannel($support, (string) $support->id));
        $this->assertFalse($roleChannel($support, 'girl'));
        $member = $this->member();
        $this->assertTrue($userChannel($member, (string) $member->id));
    }

    public function test_replying_on_a_resolved_request_counts_against_the_open_request_cap(): void
    {
        $member = $this->member();
        $resolved = $this->createRequestFor($member);
        $resolved->forceFill(['status' => SupportConversation::RESOLVED])->save();
        for ($i = 1; $i <= SupportChatService::MAX_OPEN_REQUESTS; $i++) {
            $this->createRequestFor($member);
        }
        Sanctum::actingAs($member);

        $this->postJson("/api/v1/support/requests/{$resolved->reference}/messages", ['body' => 'one more thing'])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->assertSame(SupportConversation::RESOLVED, $resolved->fresh()->status);
    }

    public function test_an_oversized_numeric_id_is_a_404_not_a_500(): void
    {
        Sanctum::actingAs($this->member());
        $this->getJson('/api/v1/support/requests/99999999999999999999')->assertNotFound();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The test environment uses the "null" broadcaster, which never authorises anything. Switch to the Pusher driver
     * with dummy credentials (nothing is sent: only the auth signature is computed) and re-register the channels.
     */
    private function useSignedBroadcaster(): void
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
            'broadcasting.connections.pusher.options.cluster' => 'mt1',
        ]);
        Broadcast::purge();
        require base_path('routes/channels.php');
    }

    private function createRequestFor(User $member, string $subject = 'Missing coins'): SupportConversation
    {
        return app(SupportChatService::class)->createRequest($member, $subject, self::VALID_MESSAGE);
    }

    private function member(string $name = 'Test Member', string $type = 'boy'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }

    /** @param array<string, string> $attributes */
    private function adminWithRole(string $roleSlug, array $attributes = []): AdminUser
    {
        $admin = $this->createAdmin($attributes);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));

        return $admin;
    }

    /** @param list<string> $permissions */
    private function adminWithPermissions(array $permissions): AdminUser
    {
        $admin = $this->createAdmin();
        $role = AdminRole::query()->create(['name' => 'Limited '.uniqid(), 'slug' => 'limited-'.uniqid()]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', $permissions)->pluck('id'));
        $admin->roles()->attach($role->id);

        return $admin;
    }

    /** @param array<string, string> $attributes */
    private function createAdmin(array $attributes = []): AdminUser
    {
        return AdminUser::query()->create([
            'name' => 'Support Administrator',
            'email' => 'admin'.uniqid().'@example.test',
            'password' => Hash::make(self::ADMIN_PASSWORD),
            ...$attributes,
        ]);
    }

    private function login(AdminUser $admin): void
    {
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::ADMIN_PASSWORD])->assertRedirect();
    }
}
