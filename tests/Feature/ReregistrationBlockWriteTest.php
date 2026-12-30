<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AccountDeletion;
use App\Models\AccountReregistrationBlock;
use App\Models\Story;
use App\Models\StoryReport;
use App\Models\User;
use App\Models\UserReport;
use App\Models\UserStatusHistory;
use App\Services\Account\AccountErasureService;
use App\Support\Auth\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

final class ReregistrationBlockWriteTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    public function test_only_a_member_suspended_by_an_admin_leaves_a_hashed_phone_block(): void
    {
        config(['legal.retention.reregistration_block_days' => 30]);
        $banned = $this->member('boy', ['phone_number' => '+919800000001']);
        $this->suspendByAdmin($banned);
        $this->deleteAccount($banned);

        $block = AccountReregistrationBlock::query()->sole();
        $this->assertSame(PhoneNumber::fingerprint('+919800000001'), $block->phone_hash);
        $this->assertSame(AccountReregistrationBlock::REASON_VIOLATION, $block->reason);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $block->blocked_until->getTimestamp(), 5);
        $this->assertTrue(AccountDeletion::query()->where('user_id', $banned->id)->sole()->violation);
    }

    public function test_an_ordinary_self_closed_or_reinstated_member_is_not_blocked(): void
    {
        $ordinary = $this->member('boy', ['phone_number' => '+919800000002']);
        $this->deleteAccount($ordinary);

        $selfClosed = $this->member('boy', ['phone_number' => '+919800000003', 'status' => 'suspended']);
        UserStatusHistory::query()->create(['user_id' => $selfClosed->id, 'from_status' => 'active', 'to_status' => 'suspended', 'reason' => 'Member requested account deletion.']);
        $this->deleteAccount($selfClosed);

        $reinstated = $this->member('boy', ['phone_number' => '+919800000004']);
        $this->suspendByAdmin($reinstated);
        $reinstated->forceFill(['status' => 'active'])->save();
        $this->deleteAccount($reinstated);

        $this->assertSame(0, AccountReregistrationBlock::query()->count());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function heldUserReports(): array
    {
        return [
            'resolved on legal hold' => [['status' => 'resolved', 'legal_hold' => true]],
            'resolved and escalated' => [['status' => 'resolved', 'escalation_status' => UserReport::ESCALATION_ESCALATED]],
            'resolved and reported to the authority' => [['status' => 'resolved', 'escalation_status' => UserReport::ESCALATION_AUTHORITY_REPORTED, 'legal_hold' => false]],
            'open and severe' => [['status' => 'open', 'priority' => 'urgent']],
            'under review child safety' => [['status' => 'under_review', 'is_sensitive' => true]],
            'dismissed on legal hold' => [['status' => 'dismissed', 'legal_hold' => true]],
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    #[DataProvider('heldUserReports')]
    public function test_a_held_user_report_keeps_the_evidence_without_blocking_the_number(array $attributes): void
    {
        [$girl, $reporter, $message] = $this->reportableChat();
        UserReport::query()->create(['reporter_user_id' => $reporter->id, 'reported_user_id' => $girl->id, 'category' => 'other', 'priority' => 'normal', ...$attributes]);

        $this->deleteAccount($girl);

        $this->assertEvidenceKept($girl, $message);
    }

    public function test_a_story_report_on_legal_hold_keeps_the_evidence_whatever_its_status(): void
    {
        [$girl, $reporter, $message] = $this->reportableChat();
        $story = Story::query()->forceCreate(['user_id' => $girl->id, 'media_type' => 'image', 'media_path' => 'stories/held.jpg', 'status' => 'approved']);
        StoryReport::query()->create(['story_id' => $story->id, 'reporter_user_id' => $reporter->id, 'category' => 'other', 'status' => 'resolved', 'priority' => 'normal', 'legal_hold' => true]);

        $this->deleteAccount($girl);

        $this->assertEvidenceKept($girl, $message);
    }

    public function test_a_dismissed_report_that_is_not_held_keeps_nothing(): void
    {
        [$girl, $reporter, $message] = $this->reportableChat();
        UserReport::query()->create(['reporter_user_id' => $reporter->id, 'reported_user_id' => $girl->id, 'category' => 'other', 'status' => 'dismissed', 'priority' => 'urgent']);

        $this->deleteAccount($girl);

        $this->assertFalse(AccountDeletion::query()->where('user_id', $girl->id)->sole()->violation);
        $this->assertSame('', DB::table('chat_messages')->where('id', $message)->value('body'));
        $this->assertDatabaseMissing('user_risk_signals', ['user_id' => $girl->id]);
        $this->assertDatabaseCount('account_reregistration_blocks', 0);
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function storyReports(): array
    {
        return [
            'on legal hold, story soft-deleted' => [['status' => 'resolved', 'legal_hold' => true], true],
            'open and urgent' => [['status' => 'open', 'priority' => 'urgent'], false],
            'open child safety, story soft-deleted' => [['status' => 'open', 'is_sensitive' => true], true],
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    #[DataProvider('storyReports')]
    public function test_a_held_story_report_keeps_the_evidence_without_blocking_the_number(array $attributes, bool $softDeleted): void
    {
        [$girl, $reporter, $message] = $this->reportableChat();
        $story = $this->reportedStory($girl, $reporter, $attributes);
        if ($softDeleted) {
            $story->delete();
            $this->assertSoftDeleted($story);
        }

        $this->deleteAccount($girl);

        $this->assertEvidenceKept($girl, $message);
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function unheldReports(): array
    {
        return [
            'dismissed story report' => ['story', ['status' => 'dismissed', 'priority' => 'urgent']],
            'resolved child safety story report' => ['story', ['status' => 'resolved', 'is_sensitive' => true]],
            'escalation closed without action' => ['user', ['status' => 'resolved', 'escalation_status' => UserReport::ESCALATION_CLOSED_NO_ACTION]],
            'open but not severe' => ['user', ['status' => 'open']],
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    #[DataProvider('unheldReports')]
    public function test_an_unheld_report_keeps_nothing(string $kind, array $attributes): void
    {
        [$girl, $reporter, $message] = $this->reportableChat();
        if ($kind === 'story') {
            $this->reportedStory($girl, $reporter, $attributes);
        } else {
            UserReport::query()->create(['reporter_user_id' => $reporter->id, 'reported_user_id' => $girl->id, 'category' => 'other', 'priority' => 'normal', ...$attributes]);
        }

        $this->deleteAccount($girl);

        $this->assertFalse(AccountDeletion::query()->where('user_id', $girl->id)->sole()->violation);
        $this->assertSame('', DB::table('chat_messages')->where('id', $message)->value('body'));
        $this->assertDatabaseMissing('user_risk_signals', ['user_id' => $girl->id]);
        $this->assertPayoutFingerprints($girl, null);
        $this->assertDatabaseCount('account_reregistration_blocks', 0);
    }

    /** @param  array<string, mixed>  $attributes */
    private function reportedStory(User $girl, User $reporter, array $attributes): Story
    {
        $story = Story::query()->forceCreate(['user_id' => $girl->id, 'media_type' => 'image', 'media_path' => 'stories/held.jpg', 'status' => 'approved']);
        StoryReport::query()->create(['story_id' => $story->id, 'reporter_user_id' => $reporter->id, 'category' => 'other', 'priority' => 'normal', ...$attributes]);

        return $story;
    }

    private function assertPayoutFingerprints(User $girl, ?string $expected): void
    {
        $account = DB::table('host_payout_accounts')->where('user_id', $girl->id)->sole();
        $this->assertSame($expected, $account->account_fingerprint);
        $this->assertSame($expected, $account->bank_fingerprint);
    }

    public function test_an_admin_suspended_member_keeps_the_chats_with_reporters_whose_report_was_not_dismissed(): void
    {
        [$girl, $reporter, $message] = $this->reportableChat();
        [, $dismissed, $dismissedMessage] = $this->reportableChat($girl);
        [, , $unrelatedMessage] = $this->reportableChat($girl);
        foreach ([[$reporter, 'resolved'], [$dismissed, 'dismissed']] as [$from, $status]) {
            UserReport::query()->create(['reporter_user_id' => $from->id, 'reported_user_id' => $girl->id, 'category' => 'other', 'status' => $status, 'priority' => 'normal']);
        }
        $this->suspendByAdmin($girl);

        $this->deleteAccount($girl);

        $this->assertSame('Her words', DB::table('chat_messages')->where('id', $message)->value('body'));
        $this->assertNotNull(DB::table('chat_messages')->where('id', $message)->value('removed_at'));
        $this->assertSame('', DB::table('chat_messages')->where('id', $dismissedMessage)->value('body'));
        $this->assertSame('', DB::table('chat_messages')->where('id', $unrelatedMessage)->value('body'));
    }

    public function test_a_hold_placed_before_the_erasure_runs_keeps_fingerprints_and_risk_signals(): void
    {
        Queue::fake();
        [$girl, $reporter, $message] = $this->reportableChat();
        $report = UserReport::query()->create(['reporter_user_id' => $reporter->id, 'reported_user_id' => $girl->id, 'category' => 'other', 'status' => 'resolved', 'priority' => 'normal']);
        $this->deleteAccount($girl);
        $this->assertFalse(AccountDeletion::query()->where('user_id', $girl->id)->sole()->violation);

        $report->forceFill(['legal_hold' => true])->save();
        app(AccountErasureService::class)->erase($girl->id);

        $this->assertEvidenceKept($girl, $message);
    }

    /** @return array<string, array{string}> */
    public static function endedSuspensions(): array
    {
        return [
            'reinstated by the admin' => ['reinstated'],
            'reinstated, later suspended automatically' => ['auto'],
            'only ever suspended automatically' => ['never'],
        ];
    }

    #[DataProvider('endedSuspensions')]
    public function test_a_suspension_that_is_not_an_admins_current_decision_keeps_no_evidence(string $history): void
    {
        [$girl, $reporter, $message] = $this->reportableChat();
        UserReport::query()->create(['reporter_user_id' => $reporter->id, 'reported_user_id' => $girl->id, 'category' => 'other', 'status' => 'resolved', 'priority' => 'normal']);
        if ($history !== 'never') {
            $this->suspendByAdmin($girl);
            $this->travel(1)->minutes();
            $girl->forceFill(['status' => 'active'])->save();
            UserStatusHistory::query()->create(['user_id' => $girl->id, 'from_status' => 'suspended', 'to_status' => 'active', 'reason' => 'Reinstated']);
            $this->travel(1)->minutes();
        }
        if ($history !== 'reinstated') {
            $girl->forceFill(['status' => 'suspended'])->save();
            UserStatusHistory::query()->create(['user_id' => $girl->id, 'from_status' => 'active', 'to_status' => 'suspended', 'reason' => 'Automatic']);
        }

        $this->deleteAccount($girl);

        $this->assertFalse(AccountDeletion::query()->where('user_id', $girl->id)->sole()->violation);
        $this->assertSame('', DB::table('chat_messages')->where('id', $message)->value('body'));
        $this->assertDatabaseMissing('user_risk_signals', ['user_id' => $girl->id]);
        $this->assertPayoutFingerprints($girl, null);
        $this->assertDatabaseCount('account_reregistration_blocks', 0);
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function suspendedStoryReports(): array
    {
        return [
            'resolved' => [['status' => 'resolved'], true],
            'open and normal' => [['status' => 'open'], true],
            'dismissed' => [['status' => 'dismissed'], false],
            'dismissed on legal hold' => [['status' => 'dismissed', 'legal_hold' => true], true],
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    #[DataProvider('suspendedStoryReports')]
    public function test_an_admin_suspended_member_keeps_the_chat_of_a_story_reporter(array $attributes, bool $kept): void
    {
        [$girl, $reporter, $message] = $this->reportableChat();
        $this->reportedStory($girl, $reporter, $attributes);
        $this->suspendByAdmin($girl);

        $this->deleteAccount($girl);

        $this->assertSame($kept ? 'Her words' : '', DB::table('chat_messages')->where('id', $message)->value('body'));
        $this->assertTrue(AccountDeletion::query()->where('user_id', $girl->id)->sole()->violation);
        $this->assertDatabaseCount('account_reregistration_blocks', 1);
    }

    /** @return array{User, User, int} the reported member, her reporter and her chat message to him */
    private function reportableChat(?User $girl = null): array
    {
        $first = $girl === null;
        $girl ??= $this->member('girl', ['phone_number' => '+919800000005']);
        $reporter = $this->member('boy');
        $stamps = ['created_at' => now(), 'updated_at' => now()];
        $conversation = DB::table('chat_conversations')->insertGetId(['boy_user_id' => $reporter->id, 'girl_user_id' => $girl->id] + $stamps);
        $message = DB::table('chat_messages')->insertGetId(['conversation_id' => $conversation, 'sender_id' => $girl->id, 'recipient_id' => $reporter->id, 'body' => 'Her words', 'idempotency_key' => (string) Str::uuid()] + $stamps);
        if ($first) {
            DB::table('host_payout_accounts')->insert(['user_id' => $girl->id, 'account_holder_name' => 'x', 'bank_name' => 'x', 'account_number' => 'x', 'account_number_last4' => '0000', 'ifsc_code' => 'x', 'account_fingerprint' => str_repeat('f', 64), 'bank_fingerprint' => str_repeat('f', 64)] + $stamps);
            DB::table('user_risk_signals')->insert(['user_id' => $girl->id, 'kind' => 'device', 'value_hmac' => str_repeat('a', 64), 'first_seen_at' => now(), 'last_seen_at' => now()]);
        }

        return [$girl, $reporter, $message];
    }

    private function assertEvidenceKept(User $girl, int $message): void
    {
        $this->assertTrue(AccountDeletion::query()->where('user_id', $girl->id)->sole()->violation);
        $this->assertSame('Her words', DB::table('chat_messages')->where('id', $message)->value('body'));
        $this->assertNotNull(DB::table('chat_messages')->where('id', $message)->value('removed_at'));
        $this->assertDatabaseHas('user_risk_signals', ['user_id' => $girl->id]);
        $this->assertPayoutFingerprints($girl, str_repeat('f', 64));
        $this->assertDatabaseCount('account_reregistration_blocks', 0);
    }
}
