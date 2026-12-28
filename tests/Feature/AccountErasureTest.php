<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\EraseDeletedAccount;
use App\Models\AccountDeletion;
use App\Models\Story;
use App\Models\User;
use App\Models\UserReport;
use App\Services\Account\AccountErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

final class AccountErasureTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    private const PHONE = '+919811111111';

    private User $user;

    private User $peer;

    private int $keptStory;

    /** A girl with a row in every table of the deletion map. */
    private function seedEverything(): void
    {
        $this->user = $this->member('girl', ['phone_number' => self::PHONE, 'email' => 'leaver@example.test', 'presence_status' => 'online']);
        $this->peer = $this->member('boy');
        [$id, $peer, $now] = [$this->user->id, $this->peer->id, now()];
        $stamps = ['created_at' => $now, 'updated_at' => $now];

        $disk = Storage::disk('local');
        $disk->put("user-profile-images/{$id}/default/a.jpg", 'x');
        $disk->put("user-profile-images/{$id}/submissions/b.jpg", 'x');
        $disk->put("user-profile-images/{$id}/variants/c.webp", 'x');
        $disk->put('stories/own.jpg', 'x');
        DB::table('users')->where('id', $id)->update(['profile_image_path' => "user-profile-images/{$id}/default/a.jpg", 'pending_profile_image_path' => "user-profile-images/{$id}/submissions/b.jpg"]);
        DB::table('user_profiles')->where('user_id', $id)->update(['bio' => 'Bio text', 'occupation' => 'Job', 'interests' => '["a"]', 'signup_latitude' => 1.5]);

        $device = $this->user->createToken('luvzy-mobile');
        DB::table('push_devices')->insert(['user_id' => $id, 'personal_access_token_id' => $device->accessToken->getKey(), 'fid' => 'synthetic-fid', 'platform' => 'android'] + $stamps);
        DB::table('password_reset_tokens')->insert(['email' => 'leaver@example.test', 'token' => 't', 'created_at' => $now]);
        DB::table('user_interactions')->insert([['user_id' => $id, 'target_user_id' => $peer, 'type' => 'like'] + $stamps, ['user_id' => $peer, 'target_user_id' => $id, 'type' => 'block'] + $stamps]);
        DB::table('interests')->insert([['user_id' => $id, 'target_user_id' => $peer] + $stamps, ['user_id' => $peer, 'target_user_id' => $id] + $stamps]);
        DB::table('community_posts')->insert(['user_id' => $id, 'body' => 'Post'] + $stamps);

        $story = fn (int $owner, string $path) => Story::query()->forceCreate(['user_id' => $owner, 'media_type' => 'image', 'media_path' => $path, 'status' => 'approved'])->id;
        $story($id, 'stories/own.jpg');
        $this->keptStory = $story($id, 'stories/reported.jpg');
        $peerStory = $story($peer, 'stories/peer.jpg');
        DB::table('story_reports')->insert(['story_id' => $this->keptStory, 'reporter_user_id' => $peer, 'category' => 'other', 'status' => 'open', 'priority' => 'normal'] + $stamps);
        DB::table('story_comments')->insert(['story_id' => $peerStory, 'user_id' => $id, 'body' => 'Comment'] + $stamps);
        DB::table('story_reactions')->insert(['story_id' => $peerStory, 'user_id' => $id, 'reaction' => 'like'] + $stamps);
        DB::table('story_views')->insert(['story_id' => $peerStory, 'user_id' => $id, 'viewed_at' => $now]);

        $conversation = DB::table('chat_conversations')->insertGetId(['boy_user_id' => $peer, 'girl_user_id' => $id] + $stamps);
        DB::table('chat_messages')->insert([
            ['conversation_id' => $conversation, 'sender_id' => $id, 'recipient_id' => $peer, 'body' => 'Her words', 'idempotency_key' => (string) Str::uuid()] + $stamps,
            ['conversation_id' => $conversation, 'sender_id' => $peer, 'recipient_id' => $id, 'body' => 'His words', 'idempotency_key' => (string) Str::uuid()] + $stamps,
        ]);

        $support = DB::table('support_conversations')->insertGetId(['user_id' => $id, 'subject' => 'Help', 'status' => 'open'] + $stamps);
        DB::table('support_messages')->insert(['support_conversation_id' => $support, 'sender_type' => 'user', 'body' => 'Help me'] + $stamps);

        $note = fn (int $owner, array $data) => ['user_id' => $owner, 'title' => 't', 'message' => 'm', 'data' => json_encode($data)] + $stamps;
        DB::table('user_notifications')->insert([
            $note($id, []),
            $note($peer, ['member_id' => $id]),
            $note($peer, ['actor_id' => $id]),
            $note($peer, ['caller_id' => $id]),
            $note($peer, ['actor_id' => $peer, 'story_id' => 999]),
        ]);
        DB::table('notification_deliveries')->insert(['user_id' => $id, 'source' => 'test', 'in_app_status' => 'sent', 'push_status' => 'sent', 'devices_targeted' => 0, 'devices_accepted' => 0, 'devices_failed' => 0] + $stamps);
        DB::table('user_notification_overrides')->insert(['user_id' => $id, 'template_key' => 'k', 'enabled' => true] + $stamps);
        DB::table('member_presence_changes')->insert(['user_id' => $id, 'to_status' => 'online', 'source' => 'member', 'created_at' => $now]);
        DB::table('call_history_clears')->insert(['user_id' => $id, 'cleared_through_call_id' => 1] + $stamps);
        DB::table('user_risk_signals')->insert(['user_id' => $id, 'kind' => 'device', 'value_hmac' => str_repeat('a', 64), 'first_seen_at' => $now, 'last_seen_at' => $now]);
        DB::table('referral_codes')->insert(['user_id' => $id, 'code' => 'SYNTH123', 'is_active' => true] + $stamps);
        UserReport::query()->create(['reporter_user_id' => $peer, 'reported_user_id' => $id, 'category' => 'other', 'status' => 'open', 'priority' => 'normal']);
        $call = DB::table('call_sessions')->insertGetId(['caller_id' => $peer, 'callee_id' => $id, 'type' => 'audio', 'mode' => 'direct', 'status' => 'ended', 'channel_name' => 'ch_x', 'idempotency_key' => 'k1'] + $stamps);
        DB::table('call_ratings')->insert(['call_session_id' => $call, 'rater_user_id' => $id, 'rated_user_id' => $peer, 'stars' => 4, 'comment' => 'Nice', 'skipped' => false] + $stamps);
    }

    private function assertErased(): void
    {
        [$id, $peer] = [$this->user->id, $this->peer->id];
        $user = DB::table('users')->find($id);
        $this->assertSame('deleted', $user->status);
        $this->assertSame('Deleted member', $user->name);
        foreach (['phone_number', 'phone_verified_at', 'email', 'remember_token', 'public_id', 'profile_image_path', 'pending_profile_image_path', 'last_seen_at'] as $column) {
            $this->assertNull($user->{$column}, $column);
        }
        $this->assertSame('offline', $user->presence_status);
        $profile = DB::table('user_profiles')->where('user_id', $id)->first();
        $this->assertSame('girl', $profile->account_type);
        foreach (['date_of_birth', 'city', 'occupation', 'bio', 'interests', 'signup_latitude'] as $column) {
            $this->assertNull($profile->{$column}, $column);
        }

        foreach (['personal_access_tokens' => 'tokenable_id', 'community_posts' => 'user_id', 'story_comments' => 'user_id', 'story_reactions' => 'user_id', 'story_views' => 'user_id',
            'support_conversations' => 'user_id', 'notification_deliveries' => 'user_id', 'user_notification_overrides' => 'user_id', 'member_presence_changes' => 'user_id',
            'call_history_clears' => 'user_id', 'user_risk_signals' => 'user_id', 'push_devices' => 'user_id', 'user_notifications' => 'user_id'] as $table => $column) {
            $this->assertSame(0, DB::table($table)->where($column, $id)->count(), $table);
        }
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        // Only the peer's block of this member stays: it is the peer's data.
        $this->assertSame([[$peer, $id, 'block']], DB::table('user_interactions')->get()->map(fn (object $row): array => [(int) $row->user_id, (int) $row->target_user_id, $row->type])->all());
        $this->assertSame(0, DB::table('interests')->count());
        $this->assertSame(0, DB::table('support_messages')->count());
        // Only the peer's notification about somebody else stays.
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $peer)->count());

        $this->assertSame([$this->keptStory], DB::table('stories')->where('user_id', $id)->pluck('id')->all());
        $this->assertNotNull(DB::table('stories')->where('id', $this->keptStory)->value('hidden_at'));
        $this->assertSame(1, DB::table('story_reports')->count());
        $this->assertSame(1, DB::table('user_reports')->where('reported_user_id', $id)->count());

        $this->assertSame('', DB::table('chat_messages')->where('sender_id', $id)->value('body'));
        $this->assertNotNull(DB::table('chat_messages')->where('sender_id', $id)->value('removed_at'));
        $this->assertSame('His words', DB::table('chat_messages')->where('sender_id', $peer)->value('body'));
        $this->assertNull(DB::table('call_ratings')->value('comment'));
        $this->assertSame(4, (int) DB::table('call_ratings')->value('stars'));
        $this->assertSame(1, DB::table('call_sessions')->count());
        $this->assertSame(0, (int) DB::table('referral_codes')->value('is_active'));
        $this->assertSame('account_deleted', DB::table('referral_codes')->value('disabled_reason'));
        $this->assertNull(DB::table('user_agreement_acceptances')->where('user_id', $id)->value('ip_address'));
        $this->assertNull(DB::table('user_agreement_acceptances')->where('user_id', $id)->value('user_agent'));
        $this->assertSame([], Storage::disk('local')->allFiles("user-profile-images/{$id}"));
        Storage::disk('local')->assertMissing('stories/own.jpg');

        $deletion = AccountDeletion::query()->where('user_id', $id)->sole();
        $this->assertSame(AccountDeletion::STATUS_COMPLETED, $deletion->status);
        $this->assertNull($deletion->reason);
        $this->assertNotNull($deletion->erased_at);
        $this->assertNull($deletion->current_step);
        $this->assertNull($deletion->last_error_code);
        $this->assertEqualsCanonicalizing(AccountErasureService::STEPS, $deletion->completed_steps);
    }

    public function test_every_part_of_the_map_is_erased_and_the_old_sign_in_reaches_nothing(): void
    {
        config(['auth.legacy_email_auth_enabled' => true]);
        $this->seedEverything();
        $token = $this->user->createToken('luvzy-mobile')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE', 'reason' => 'Bye'])
            ->assertOk()->assertJsonPath('data.erasure', 'scheduled');

        $this->assertErased();
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['email' => 'leaver@example.test', 'password' => 'password'])->assertUnprocessable();
        // The number is free again (not banned): it belongs to no account any more.
        $this->assertSame(0, User::query()->where('phone_number', self::PHONE)->count());
    }

    public function test_the_job_runs_after_the_account_is_locked_and_a_second_run_changes_nothing(): void
    {
        $this->seedEverything();
        Queue::fake();
        $this->deleteAccount($this->user);

        Queue::assertPushed(EraseDeletedAccount::class, fn (EraseDeletedAccount $job): bool => $job->userId === $this->user->id);
        $this->assertSame('deleted', $this->user->fresh()->status);
        $this->assertNull($this->user->fresh()->phone_number);
        $this->assertSame(0, $this->user->tokens()->count());
        Storage::disk('local')->assertExists('stories/own.jpg');

        app(AccountErasureService::class)->erase($this->user->id);
        $first = AccountDeletion::query()->sole()->toArray();
        app(AccountErasureService::class)->erase($this->user->id);
        $this->assertErased();
        $this->assertSame($first, AccountDeletion::query()->sole()->toArray());
    }

    public static function failingSteps(): array
    {
        // step => a table the step is the first to touch
        return collect([
            'tokens' => '"push_devices"', 'social' => '"community_posts"', 'stories' => '"stories"', 'chat' => '"chat_messages"',
            'support' => '"support_conversations"', 'notifications' => '"notification_deliveries"', 'profile' => '"user_profiles"',
            'financial_pii' => '"spotlight_bookings"', 'referrals' => '"referral_codes"', 'identity' => '"user_agreement_acceptances"',
            'files' => null, 'complete' => '"erased_at"',
        ])->map(fn (?string $needle, string $step): array => [$step, $needle])->all();
    }

    #[DataProvider('failingSteps')]
    public function test_a_failed_step_is_recorded_without_personal_data_and_resumes(string $step, ?string $needle): void
    {
        $this->seedEverything();
        Queue::fake();
        $this->deleteAccount($this->user);
        $disk = Storage::disk('local');

        $failing = true;
        if ($needle === null) {
            $broken = Mockery::mock($disk);
            $broken->shouldReceive('deleteDirectory')->andThrow(new RuntimeException('secret path'));
            Storage::set('local', $broken);
        } else {
            DB::connection()->beforeExecuting(function (string $query) use (&$failing, $needle): void {
                $write = str_starts_with($query, 'update') || str_starts_with($query, 'delete') || str_contains($needle, 'stories');
                if ($failing && $write && str_contains($query, $needle)) {
                    throw new RuntimeException('secret detail');
                }
            });
        }

        try {
            app(AccountErasureService::class)->erase($this->user->id);
            $this->fail('The step should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame("account_erasure_failed: {$step} (RuntimeException)", $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        $deletion = AccountDeletion::query()->sole();
        $this->assertSame(AccountDeletion::STATUS_FAILED, $deletion->status);
        $this->assertSame($step, $deletion->current_step);
        $this->assertSame('RuntimeException', $deletion->last_error_code);
        $this->assertNotContains($step, $deletion->completed_steps);

        $failing = false;
        Storage::set('local', $disk);
        app(AccountErasureService::class)->erase($this->user->id);

        $this->assertErased();
        $this->assertSame(2, AccountDeletion::query()->sole()->attempts);
    }

    public function test_the_resume_command_queues_unfinished_erasures_only(): void
    {
        Queue::fake();
        $users = collect(['pending', 'failed', 'erasing', 'completed'])->mapWithKeys(function (string $status): array {
            $user = $this->member();
            $this->deleteAccount($user);
            DB::table('account_deletions')->where('user_id', $user->id)->update(['status' => $status]);

            return [$status => $user->id];
        });
        Queue::fake();
        // Release the unique locks the fake queue kept.
        cache()->flush();

        $this->artisan('accounts:resume-erasures')->expectsOutput('Queued 2 account erasures.')->assertSuccessful();
        $this->travel(31)->minutes();
        Queue::fake();
        cache()->flush();
        $this->artisan('accounts:resume-erasures')->expectsOutput('Queued 3 account erasures.')->assertSuccessful();
        Queue::assertNotPushed(EraseDeletedAccount::class, fn (EraseDeletedAccount $job): bool => $job->userId === $users['completed']);
    }
}
