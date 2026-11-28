<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\SupportConversation;
use App\Models\User;
use App\Services\Support\SupportChatService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Contact requests: public SR-XXXXXXXX reference, topic, reference-addressed member API, notification link, admin props/search. */
final class SupportReferenceTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'My coins are missing since yesterday.';

    private const ADMIN_PASSWORD = 'correct-horse-battery-staple';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        RateLimiter::clear('support-request');
        RateLimiter::clear('support-send');
    }

    // ---------------------------------------------------------------- reference

    public function test_a_new_request_gets_a_reference_in_the_documented_format(): void
    {
        $request = $this->createRequestFor($this->member());

        $this->assertMatchesRegularExpression('/^'.SupportConversation::REFERENCE_PATTERN.'$/', $request->reference);
        $this->assertSame(11, strlen($request->reference));
        $this->assertSame($request->reference, $request->fresh()->reference);
    }

    public function test_references_never_contain_ambiguous_characters_and_are_unique(): void
    {
        $seen = [];
        for ($i = 0; $i < 300; $i++) {
            $reference = SupportConversation::newReference();
            $this->assertMatchesRegularExpression('/^SR-[2-9A-HJKMNP-Z]{8}$/', $reference);
            $this->assertDoesNotMatchRegularExpression('/^SR-.*[01OIL]/', $reference);
            $seen[$reference] = true;
        }
        $this->assertGreaterThan(295, count($seen));

        $member = $this->member();
        $references = [];
        for ($i = 0; $i < 20; $i++) {
            $references[] = SupportConversation::query()->create(['user_id' => $member->id, 'subject' => 'Topic '.$i, 'status' => 'open'])->reference;
        }
        $this->assertCount(20, array_unique($references));
    }

    public function test_the_reference_column_is_unique_in_the_database(): void
    {
        $first = $this->createRequestFor($this->member());
        $other = SupportConversation::query()->create(['user_id' => $first->user_id, 'subject' => 'Another one', 'status' => 'open']);

        $this->expectException(QueryException::class);
        DB::table('support_conversations')->where('id', $other->id)->update(['reference' => $first->reference]);
    }

    public function test_an_explicit_reference_is_kept_by_the_creating_hook(): void
    {
        $member = $this->member();
        $kept = SupportConversation::query()->forceCreate(['user_id' => $member->id, 'subject' => 'Explicit', 'status' => 'open', 'reference' => 'SR-ABCDEFGH']);
        $this->assertSame('SR-ABCDEFGH', $kept->fresh()->reference);
    }

    public function test_the_migration_backfills_a_reference_for_existing_rows(): void
    {
        $member = $this->member();
        $migration = require database_path('migrations/2026_11_22_000003_add_reference_and_topic_to_support_conversations.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('support_conversations', 'reference'));
        $this->assertFalse(Schema::hasColumn('support_conversations', 'topic'));

        foreach (['One', 'Two', 'Three'] as $subject) {
            DB::table('support_conversations')->insert(['user_id' => $member->id, 'subject' => $subject, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        }

        $migration->up();

        $this->assertTrue(Schema::hasColumn('support_conversations', 'reference'));
        $this->assertTrue(Schema::hasColumn('support_conversations', 'topic'));
        $rows = DB::table('support_conversations')->get();
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertMatchesRegularExpression('/^'.SupportConversation::REFERENCE_PATTERN.'$/', (string) $row->reference);
            $this->assertNull($row->topic);
        }
        $this->assertCount(3, $rows->pluck('reference')->unique());
    }

    // ---------------------------------------------------------------- topic

    public function test_topic_is_required_and_must_be_listed(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Sanctum::actingAs($this->member());

        $this->postJson('/api/v1/support/requests', ['subject' => 'Coins', 'message' => self::MESSAGE])->assertUnprocessable()
            ->assertJsonPath('errors.topic.0', 'Choose a topic.');
        $this->postJson('/api/v1/support/requests', ['topic' => '', 'subject' => 'Coins', 'message' => self::MESSAGE])->assertUnprocessable()
            ->assertJsonPath('errors.topic.0', 'Choose a topic.');
        foreach (['bogus', 'Coins', 'HOST_PLAN', 'billing', ['coins']] as $invalid) {
            $this->postJson('/api/v1/support/requests', ['topic' => $invalid, 'subject' => 'Coins', 'message' => self::MESSAGE])->assertUnprocessable()
                ->assertJsonValidationErrors(['topic']);
        }
        $this->postJson('/api/v1/support/requests', ['topic' => 'bogus', 'subject' => 'Coins', 'message' => self::MESSAGE])
            ->assertJsonPath('errors.topic.0', 'Choose one of the listed topics.');
        $this->assertSame(0, SupportConversation::query()->count());
    }

    public function test_every_listed_topic_is_accepted_and_stored(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->assertSame(['account', 'coins', 'earnings', 'host_plan', 'safety', 'technical'], array_keys(SupportConversation::TOPICS));
        $member = $this->member();
        Sanctum::actingAs($member);

        foreach (array_keys(SupportConversation::TOPICS) as $topic) {
            $reference = $this->postJson('/api/v1/support/requests', ['topic' => $topic, 'subject' => 'About '.$topic, 'message' => self::MESSAGE])
                ->assertCreated()->assertJsonPath('data.topic', $topic)->json('data.reference');
            $this->assertSame($topic, SupportConversation::query()->where('reference', $reference)->value('topic'));
            // Resolve so the open-request cap does not interfere.
            SupportConversation::query()->where('reference', $reference)->update(['status' => 'resolved']);
        }
    }

    public function test_the_service_stores_unknown_topics_as_null_and_topic_is_optional(): void
    {
        $member = $this->member();
        $service = app(SupportChatService::class);

        $this->assertNull($service->createRequest($member, 'No topic here', self::MESSAGE)->topic);
        $this->assertNull($service->createRequest($member, 'Bad topic here', self::MESSAGE, 'bogus')->topic);
        $this->assertSame('safety', $service->createRequest($member, 'Good topic here', self::MESSAGE, 'safety')->topic);
        $this->assertSame('Host plan', SupportConversation::topicLabel('host_plan'));
        $this->assertNull(SupportConversation::topicLabel(null));
        $this->assertNull(SupportConversation::topicLabel('bogus'));
    }

    // ---------------------------------------------------------------- member API addressing

    public function test_member_payloads_have_reference_and_topic_but_no_id(): void
    {
        $member = $this->member();
        Sanctum::actingAs($member);

        $created = $this->postJson('/api/v1/support/requests', ['topic' => 'host_plan', 'subject' => 'My plan', 'message' => self::MESSAGE])->assertCreated();
        $reference = $created->json('data.reference');
        $this->assertMatchesRegularExpression('/^'.SupportConversation::REFERENCE_PATTERN.'$/', $reference);
        $created->assertJsonPath('data.topic', 'host_plan');
        $this->assertArrayNotHasKey('id', $created->json('data'));

        $thread = $this->getJson("/api/v1/support/requests/{$reference}")->assertOk()->assertJsonPath('data.reference', $reference)->assertJsonPath('data.topic', 'host_plan');
        $this->assertArrayNotHasKey('id', $thread->json('data'));

        $list = $this->getJson('/api/v1/support/requests')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reference', $reference)->assertJsonPath('data.0.topic', 'host_plan');
        $this->assertArrayNotHasKey('id', $list->json('data.0'));
    }

    public function test_numeric_ids_and_malformed_references_are_404_on_every_member_route(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $member = $this->member();
        $request = $this->createRequestFor($member);
        Sanctum::actingAs($member);

        $malformed = [
            (string) $request->id, '1', '0', '99999999999999999999',
            'SR-ABCDEFG',      // 7 chars
            'SR-ABCDEFGHJ',    // 9 chars
            'sr-'.substr($request->reference, 3), // wrong-case prefix
            strtolower($request->reference),
            'SR-ABCDEFG0',     // 0 not in the alphabet
            'SR-ABCDEFG1',     // 1 not in the alphabet
            'SR-ABCDEFGO',     // O not in the alphabet
            'SR-ABCDEFGI',     // I not in the alphabet
            'SR-ABCDEFGL',     // L not in the alphabet
            substr($request->reference, 3), // missing prefix
        ];
        foreach ($malformed as $segment) {
            $this->getJson('/api/v1/support/requests/'.$segment)->assertNotFound();
            $this->postJson('/api/v1/support/requests/'.$segment.'/messages', ['body' => 'hello there'])->assertNotFound();
            $this->patchJson('/api/v1/support/requests/'.$segment.'/read')->assertNotFound();
        }
        $this->assertSame(1, DB::table('support_messages')->count());
    }

    public function test_a_well_formed_but_unknown_reference_is_404(): void
    {
        Sanctum::actingAs($this->member());

        $this->getJson('/api/v1/support/requests/SR-ZZZZZZZZ')->assertNotFound();
        $this->postJson('/api/v1/support/requests/SR-ZZZZZZZZ/messages', ['body' => 'hello there'])->assertNotFound();
        $this->patchJson('/api/v1/support/requests/SR-ZZZZZZZZ/read')->assertNotFound();
    }

    public function test_another_members_reference_is_404_and_changes_nothing(): void
    {
        $alice = $this->member('Alice');
        $bob = $this->member('Bob');
        $aliceRequest = $this->createRequestFor($alice);
        $messages = DB::table('support_messages')->count();

        Sanctum::actingAs($bob);
        $this->getJson("/api/v1/support/requests/{$aliceRequest->reference}")->assertNotFound();
        $this->postJson("/api/v1/support/requests/{$aliceRequest->reference}/messages", ['body' => 'intruder here'])->assertNotFound();
        $this->patchJson("/api/v1/support/requests/{$aliceRequest->reference}/read")->assertNotFound();
        $this->getJson('/api/v1/support/requests')->assertOk()->assertJsonCount(0, 'data');

        $this->assertSame($messages, DB::table('support_messages')->count());
        $this->assertNull(DB::table('support_messages')->where('support_conversation_id', $aliceRequest->id)->value('read_at'));
    }

    public function test_the_service_scopes_ownership_by_reference(): void
    {
        $alice = $this->member('Alice');
        $bob = $this->member('Bob');
        $request = $this->createRequestFor($alice);
        $service = app(SupportChatService::class);

        $this->assertSame($request->id, $service->ownedRequest($alice, $request->reference)->id);
        $this->expectException(ModelNotFoundException::class);
        $service->ownedRequest($bob, $request->reference);
    }

    // ---------------------------------------------------------------- notification

    public function test_the_team_reply_notification_links_by_reference(): void
    {
        $member = $this->member();
        $request = $this->createRequestFor($member);
        $admin = $this->adminWithRole('customer-support');

        app(SupportChatService::class)->reply($admin, $request, 'We are on it');

        $notification = DB::table('user_notifications')->where('user_id', $member->id)->where('type', 'support.reply')->first();
        $this->assertNotNull($notification);
        $data = json_decode($notification->data, true);
        $this->assertSame(['path' => '/contact-us/'.$request->reference, 'request_reference' => $request->reference], $data);
        $this->assertArrayNotHasKey('request_id', $data);
        $this->assertStringNotContainsString('?request=', $notification->data);
    }

    // ---------------------------------------------------------------- admin

    public function test_admin_index_rows_include_reference_and_topic_label(): void
    {
        $member = $this->member('Alice Open');
        $request = app(SupportChatService::class)->createRequest($member, 'Plan question', self::MESSAGE, 'host_plan');
        $this->createRequestFor($member, 'No topic request');
        $this->login($this->adminWithRole('customer-support'));

        $this->get('/admin/contact-requests')->assertOk()->assertInertia(function ($page) use ($request): void {
            $rows = collect($page->toArray()['props']['requests']['data'])->keyBy('id');
            $this->assertSame($request->reference, $rows[$request->id]['reference']);
            $this->assertSame('Host plan', $rows[$request->id]['topic']);
            $this->assertSame($request->id, $rows[$request->id]['id']);
            $this->assertNull($rows->firstWhere('subject', 'No topic request')['topic']);
            $this->assertMatchesRegularExpression('/^'.SupportConversation::REFERENCE_PATTERN.'$/', $rows->firstWhere('subject', 'No topic request')['reference']);
        });
    }

    public function test_admin_show_includes_reference_and_topic_label(): void
    {
        $request = app(SupportChatService::class)->createRequest($this->member(), 'Safety worry', self::MESSAGE, 'technical');
        $this->login($this->adminWithRole('customer-support'));

        $this->get("/admin/contact-requests/{$request->id}")->assertOk()->assertInertia(fn ($page) => $page->component('Admin/ContactRequests/Show')
            ->where('request.id', $request->id)->where('request.reference', $request->reference)->where('request.topic', 'Technical issue'));
    }

    public function test_admin_search_finds_a_request_by_exact_reference_case_insensitively(): void
    {
        $member = $this->member();
        $target = $this->createRequestFor($member, 'Target request');
        $this->createRequestFor($member, 'Other request');
        $this->login($this->adminWithRole('customer-support'));

        foreach ([$target->reference, strtolower($target->reference), ' '.strtolower($target->reference)] as $term) {
            $this->get('/admin/contact-requests?status=all&search='.urlencode($term))->assertOk()
                ->assertInertia(fn ($page) => $page->has('requests.data', 1)->where('requests.data.0.id', $target->id)->where('requests.data.0.reference', $target->reference));
        }
        // Partial references do not match (exact only).
        $this->get('/admin/contact-requests?status=all&search='.urlencode(substr($target->reference, 0, 7)))->assertOk()
            ->assertInertia(fn ($page) => $page->has('requests.data', 0));
        // Admin URLs still use numeric ids.
        $this->get("/admin/contact-requests/{$target->id}")->assertOk();
        $this->get("/admin/contact-requests/{$target->reference}")->assertNotFound();
    }

    // ---------------------------------------------------------------- helpers

    private function createRequestFor(User $member, string $subject = 'Missing coins'): SupportConversation
    {
        return app(SupportChatService::class)->createRequest($member, $subject, self::MESSAGE);
    }

    private function member(string $name = 'Test Member'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }

    private function adminWithRole(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Support Administrator',
            'email' => 'admin'.uniqid().'@example.test',
            'password' => Hash::make(self::ADMIN_PASSWORD),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));

        return $admin;
    }

    private function login(AdminUser $admin): void
    {
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::ADMIN_PASSWORD])->assertRedirect();
    }
}
