<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\AccountDeletion;
use App\Models\AccountReregistrationBlock;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StoryReport;
use App\Models\User;
use App\Models\UserReport;
use App\Services\Admin\UserReportReviewService;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Stories\StoryPurger;
use App\Support\Auth\PhoneNumber;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

/** Regressions for blocking, deletion evidence, phone linking and sensitive story reports. All content is placeholder text. */
final class ComplianceHardeningTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_blocking_answers_the_same_for_any_id_and_writes_only_for_a_real_counterpart(): void
    {
        [$boy, $otherBoy, $girl] = [$this->member('boy'), $this->member('boy'), $this->member('girl')];
        $this->actingAs($boy);

        foreach ([999999, $boy->id, $otherBoy->id, $girl->id] as $id) {
            $this->postJson('/api/v1/safety/blocked', ['user_id' => $id, 'scope' => 'all'])
                ->assertOk()->assertJsonPath('blocked', 'all')->assertJsonPath('user_id', $id)->assertJsonMissingPath('name');
        }

        $this->assertSame([$girl->id], DB::table('user_interactions')->pluck('target_user_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_the_blocked_list_hides_the_details_of_members_the_blocker_could_not_open(): void
    {
        $boy = $this->member('boy');
        $visible = $this->member('girl');
        $suspended = $this->member('girl', ['status' => 'suspended']);
        $unverified = $this->member('girl', ['is_verified' => false]);
        foreach ([$suspended, $unverified] as $met) {
            $this->conversation($boy, $met);
        }
        $this->actingAs($boy);
        foreach ([$visible, $suspended, $unverified] as $girl) {
            $this->postJson('/api/v1/safety/blocked', ['user_id' => $girl->id, 'scope' => 'all'])->assertOk();
        }

        $rows = collect($this->getJson('/api/v1/safety/blocked')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame([$visible->name, 25], [$rows[$visible->id]['name'], $rows[$visible->id]['age']]);
        foreach ([$suspended, $unverified] as $hidden) {
            $this->assertSame(['Member', null, null], [$rows[$hidden->id]['name'], $rows[$hidden->id]['age'], $rows[$hidden->id]['photo']]);
            $this->assertArrayNotHasKey('handle', $rows[$hidden->id]);
        }
    }

    public function test_deleting_with_an_open_serious_report_keeps_that_chat_until_the_purge_without_blocking_the_phone(): void
    {
        $girl = $this->member('girl', ['phone_number' => '+919800000001']);
        [$reporter, $other] = [$this->member('boy'), $this->member('boy')];
        $reported = $this->conversation($reporter, $girl);
        $unrelated = $this->conversation($other, $girl);
        $report = $this->report($reporter, $girl, ['category' => 'csam', 'is_sensitive' => true, 'priority' => 'urgent']);

        $this->deleteAccount($girl);

        $this->assertTrue(AccountDeletion::query()->sole()->violation);
        $this->assertFalse(AccountReregistrationBlock::blocksPhone('+919800000001'));
        $this->assertSame('Her words', DB::table('chat_messages')->where('id', $reported)->value('body'));
        $this->assertNotNull(DB::table('chat_messages')->where('id', $reported)->value('removed_at'));
        $this->assertSame('', DB::table('chat_messages')->where('id', $unrelated)->value('body'));
        $thread = DB::table('chat_messages')->where('id', $reported)->value('conversation_id');
        $this->actingAs($reporter)->getJson("/api/v1/chat/conversations/{$thread}/messages")->assertOk()->assertDontSee('Her words');

        // Still under review at the end of the period: deferred. Decided: the retained text is erased.
        $this->travel(181)->days();
        $this->artisan('accounts:purge-deletion-retention')->assertSuccessful();
        $this->assertSame('Her words', DB::table('chat_messages')->where('id', $reported)->value('body'));
        $report->forceFill(['status' => 'resolved'])->save();
        $this->artisan('accounts:purge-deletion-retention')->assertSuccessful();
        $this->assertSame('', DB::table('chat_messages')->where('id', $reported)->value('body'));
    }

    public function test_a_closed_report_leads_to_normal_erasure(): void
    {
        $girl = $this->member('girl', ['phone_number' => '+919800000002']);
        $reporter = $this->member('boy');
        $message = $this->conversation($reporter, $girl);
        $this->report($reporter, $girl, ['category' => 'csam', 'is_sensitive' => true, 'priority' => 'urgent', 'status' => 'dismissed']);

        $this->deleteAccount($girl);

        $this->assertFalse(AccountDeletion::query()->sole()->violation);
        $this->assertDatabaseCount('account_reregistration_blocks', 0);
        $this->assertSame('', DB::table('chat_messages')->where('id', $message)->value('body'));
    }

    public function test_a_blocked_thread_stays_hidden_after_the_blocked_member_deletes(): void
    {
        [$girl, $boy] = [$this->member('girl'), $this->member('boy')];
        $this->conversation($boy, $girl);
        $this->actingAs($girl)->postJson('/api/v1/safety/blocked', ['user_id' => $boy->id, 'scope' => 'all'])->assertOk();

        $this->deleteAccount($boy);

        $this->assertDatabaseHas('user_interactions', ['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'block']);
        $this->actingAs($girl)->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonPath('data', []);
    }

    public function test_an_escalated_report_is_held_and_never_purged(): void
    {
        $this->seed(AdminAccessSeeder::class);
        [$girl, $boy] = [$this->member('girl'), $this->member('boy')];
        $story = $this->liveStory($girl);
        $this->actingAs($boy)->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'csam'])->assertCreated();
        $report = UserReport::query()->sole();
        $this->actingAsAdmin($this->admin('super-admin'));

        $this->patch("/admin/child-safety-reports/{$report->id}/escalation", ['escalation_status' => 'escalated'])->assertSessionHasNoErrors();

        $this->assertTrue($report->fresh()->legal_hold);
        $this->assertTrue(StoryReport::query()->sole()->legal_hold);
        $report->fresh()->forceFill(['status' => 'resolved', 'legal_hold' => false])->save();
        StoryReport::query()->update(['status' => 'resolved', 'legal_hold' => false]);
        $this->deleteAccount($girl);
        $this->travel(181)->days();
        $this->artisan('accounts:purge-deletion-retention')->assertSuccessful();
        $this->assertDatabaseCount('user_reports', 1);
    }

    #[DataProvider('clients')]
    public function test_a_blocked_phone_cannot_be_linked(string $client): void
    {
        $user = User::factory()->create(['email' => 'linker@example.test', 'status' => 'active']);
        $user->forceFill(['phone_number' => null, 'phone_verified_at' => null])->save();
        $phone = '+919876543210';
        $body = ['email' => $user->email, 'password' => 'password', 'phone' => $phone];
        $headers = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];
        $challenge = $this->withHeaders($headers)->postJson("/api/v1/{$client}/auth/phone/link/request", $body)->assertSuccessful()->json('challenge_id');
        AccountReregistrationBlock::query()->create(['phone_hash' => PhoneNumber::fingerprint($phone), 'reason' => 'violation', 'blocked_until' => now()->addDay()]);

        $this->postJson("/api/v1/{$client}/auth/phone/link/verify", ['phone' => $phone, 'challenge_id' => $challenge, 'otp' => '123456'])
            ->assertForbidden()->assertJsonPath('code', 'registration_blocked');
        // The request stage gives away nothing about the number; only verify refuses it.
        $this->postJson("/api/v1/{$client}/auth/phone/link/request", $body)->assertStatus(202)->assertJsonStructure(['challenge_id']);
        $this->assertNull($user->fresh()->phone_number);
    }

    public static function clients(): array
    {
        return ['app' => ['app'], 'website' => ['website']];
    }

    public function test_a_sensitive_story_report_hides_and_protects_the_story_until_reviewed(): void
    {
        $this->seed(AdminAccessSeeder::class);
        [$girl, $boy] = [$this->member('girl'), $this->member('boy')];
        $story = $this->liveStory($girl);
        $this->actingAs($boy)->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'minor_involved'])->assertCreated();

        $this->assertNotNull($story->fresh()->hidden_at);
        $this->assertFalse(StoryReport::query()->sole()->legal_hold);
        $this->assertFalse(app(StoryPurger::class)->purge($story, evenIfProtected: true));

        $moderator = $this->admin('super-admin');
        $restricted = $this->admin('super-admin', ['stories.view', 'stories.remove', 'stories.approve']);
        $this->actingAsAdmin($restricted);
        $this->get("/admin/stories/{$story->id}")->assertNotFound();
        $this->get("/admin/stories/{$story->id}/media")->assertNotFound();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false])->assertNotFound();
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Synthetic reason'])->assertSessionHasErrors('reason');
        $this->patch("/admin/stories/{$story->id}/status", ['status' => 'removed', 'reason' => 'Synthetic reason'])->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists($story->media_path);

        $this->actingAsAdmin($moderator);
        $this->get("/admin/stories/{$story->id}/media")->assertOk();
        app(UserReportReviewService::class)->transition(Request::create('/'), $moderator, UserReport::query()->sole(), 'dismissed', 'Synthetic reason');
        $this->assertSame('dismissed', StoryReport::query()->sole()->status);
        $this->assertTrue(app(StoryPurger::class)->purge($story, evenIfProtected: true));
    }

    public function test_an_ordinary_story_report_does_not_hide_the_story(): void
    {
        $story = $this->liveStory($this->member('girl'));

        $this->actingAs($this->member('boy'))->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'spam'])->assertCreated();

        $this->assertNull($story->fresh()->hidden_at);
    }

    public function test_saved_profile_text_does_not_block_other_changes(): void
    {
        $boy = $this->member('boy');
        $boy->profile->forceFill(['bio' => 'mail someone@example.com', 'interests' => ['paid meet']])->save();
        $this->actingAs($boy);
        $base = ['date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Mysuru'];

        $this->patchJson('/api/v1/home/profile', $base + ['bio' => 'mail someone@example.com', 'interests' => ['paid meet', 'Music'], 'occupation' => 'B.Tech student'])->assertOk();
        $this->patchJson('/api/v1/home/profile', $base + ['bio' => 'call me on 98765 43210'])->assertUnprocessable()->assertJsonValidationErrors('bio');
    }

    public function test_admin_write_paths_refuse_a_deleted_account(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $girl = $this->member('girl');
        $wallet = DB::table('wallet_accounts')->insertGetId(['user_id' => $girl->id, 'asset_type' => 'coin', 'unit_code' => 'COIN', 'created_at' => now(), 'updated_at' => now()]);
        $this->deleteAccount($girl);
        $this->actingAsAdmin($this->admin('super-admin'));
        $reason = 'Synthetic reason text';

        $this->patchJson("/admin/profile-image-reviews/{$girl->id}", ['decision' => 'rejected', 'reason' => $reason])->assertJsonValidationErrors('status');
        $this->patchJson("/admin/users/{$girl->id}/payout-account/verification", ['verification_status' => 'verified', 'expected_updated_at' => now()->toISOString(), 'reason' => $reason])->assertJsonValidationErrors('status');
        $this->putJson("/admin/notifications/automatic/users/{$girl->id}/overrides", ['template_key' => AutomaticNotificationKeys::all()[0], 'enabled' => false, 'reason' => $reason])->assertUnprocessable();
        $this->deleteJson("/admin/notifications/automatic/users/{$girl->id}/overrides", ['reason' => $reason])->assertJsonValidationErrors('status');
        $this->patchJson("/admin/wallets/{$wallet}/adjustments", ['direction' => 'credit', 'units' => 1, 'idempotency_key' => (string) Str::uuid(), 'reason' => $reason])->assertJsonValidationErrors('status');
        $this->assertDatabaseCount('wallet_ledger_entries', 0);
    }

    public function test_a_deleted_row_takes_no_new_personal_data(): void
    {
        $user = $this->member('boy');
        $this->deleteAccount($user);

        foreach (['name' => 'Someone', 'email' => 'back@example.test', 'profile_image_path' => 'x.jpg'] as $field => $value) {
            try {
                User::query()->findOrFail($user->id)->forceFill([$field => $value])->save();
                $this->fail($field.' was written');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('completed', AccountDeletion::query()->sole()->status);
    }

    /** A thread with one message from the girl; returns the message id. */
    private function conversation(User $boy, User $girl): int
    {
        $stamps = ['created_at' => now(), 'updated_at' => now()];
        $conversation = DB::table('chat_conversations')->insertGetId(['boy_user_id' => $boy->id, 'girl_user_id' => $girl->id] + $stamps);

        return DB::table('chat_messages')->insertGetId(['conversation_id' => $conversation, 'sender_id' => $girl->id, 'recipient_id' => $boy->id, 'body' => 'Her words', 'idempotency_key' => (string) Str::uuid()] + $stamps);
    }

    private function report(User $reporter, User $reported, array $attributes): UserReport
    {
        return UserReport::query()->create($attributes + ['reporter_user_id' => $reporter->id, 'reported_user_id' => $reported->id, 'status' => 'open']);
    }

    private function liveStory(User $owner): Story
    {
        return Story::query()->create([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local'),
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);
    }

    /** @param  list<string>|null  $onlyPermissions  a custom role with just these, instead of the seeded one */
    private function admin(string $roleSlug, ?array $onlyPermissions = null): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Test Administrator',
            'email' => uniqid().'@example.test',
            'password' => Hash::make('correct-horse-battery-1'),
            'is_active' => true,
        ]);
        if ($onlyPermissions === null) {
            $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));

            return $admin;
        }
        $role = AdminRole::query()->create(['name' => 'Story moderator', 'slug' => 'story-moderator']);
        $role->permissions()->attach(DB::table('admin_permissions')->whereIn('slug', $onlyPermissions)->pluck('id'));
        $admin->roles()->attach($role->id);

        return $admin;
    }
}
