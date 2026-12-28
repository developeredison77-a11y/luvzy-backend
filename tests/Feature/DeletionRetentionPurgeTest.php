<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AccountDeletion;
use App\Models\AccountReregistrationBlock;
use App\Models\Story;
use App\Models\User;
use App\Models\UserReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

final class DeletionRetentionPurgeTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    /** A deleted member with a reported story, a report against her and an admin ban. */
    private function deletedWithRecords(User $reporter, bool $hold): User
    {
        $user = $this->member('girl', ['phone_number' => '+9198'.random_int(10000000, 99999999)]);
        $this->suspendByAdmin($user);
        Storage::disk('local')->put("stories/{$user->id}.jpg", 'x');
        $story = Story::query()->forceCreate(['user_id' => $user->id, 'media_type' => 'image', 'media_path' => "stories/{$user->id}.jpg", 'status' => 'approved']);
        DB::table('story_reports')->insert(['story_id' => $story->id, 'reporter_user_id' => $reporter->id, 'category' => 'other', 'status' => 'open', 'priority' => 'normal', 'created_at' => now(), 'updated_at' => now()]);
        $report = UserReport::query()->create(['reporter_user_id' => $reporter->id, 'reported_user_id' => $user->id, 'category' => 'other', 'status' => 'open', 'priority' => 'normal', 'legal_hold' => $hold]);
        DB::table('user_risk_signals')->insert(['user_id' => $user->id, 'kind' => 'device', 'value_hmac' => str_repeat('a', 64), 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $this->deleteAccount($user);

        return $user;
    }

    public function test_records_stay_until_retain_until_and_a_legal_hold_is_respected(): void
    {
        $reporter = $this->member();
        $plain = $this->deletedWithRecords($reporter, false);
        $held = $this->deletedWithRecords($reporter, true);

        $this->artisan('accounts:purge-deletion-retention')->assertSuccessful();
        $this->assertSame(2, UserReport::query()->count());
        $this->assertSame(2, Story::query()->count());

        $this->travel(181)->days();
        $this->artisan('accounts:purge-deletion-retention')->assertSuccessful();

        $this->assertSame([$held->id], UserReport::query()->pluck('reported_user_id')->all());
        $this->assertSame([$held->id], Story::withTrashed()->pluck('user_id')->all());
        $this->assertSame(0, DB::table('user_status_histories')->where('user_id', $plain->id)->count());
        $this->assertSame(0, DB::table('user_risk_signals')->where('user_id', $plain->id)->count());
        $this->assertNotSame(0, DB::table('user_status_histories')->where('user_id', $held->id)->count());
        $this->assertNotNull(AccountDeletion::query()->where('user_id', $plain->id)->value('retention_purged_at'));
        $this->assertNull(AccountDeletion::query()->where('user_id', $held->id)->value('retention_purged_at'));
        $this->assertSame(0, AccountReregistrationBlock::query()->count());
        Storage::disk('local')->assertMissing("stories/{$plain->id}.jpg");
        Storage::disk('local')->assertExists("stories/{$held->id}.jpg");
    }

    public function test_closed_without_action_is_purged_while_an_escalation_keeps_the_records(): void
    {
        $reporter = $this->member();
        $closed = $this->deletedWithRecords($reporter, false);
        $escalated = $this->deletedWithRecords($reporter, false);
        $reported = $this->deletedWithRecords($reporter, false);
        foreach ([[$closed, 'closed_no_action'], [$escalated, 'escalated'], [$reported, 'authority_reported']] as [$user, $status]) {
            DB::table('user_reports')->where('reported_user_id', $user->id)
                ->update(['is_sensitive' => true, 'status' => 'resolved', 'escalation_status' => $status, 'legal_hold' => false]);
        }

        $this->travel(181)->days();
        $this->artisan('accounts:purge-deletion-retention')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$escalated->id, $reported->id], UserReport::query()->pluck('reported_user_id')->all());
        $this->assertNotNull(AccountDeletion::query()->where('user_id', $closed->id)->value('retention_purged_at'));
        $this->assertNull(AccountDeletion::query()->where('user_id', $escalated->id)->value('retention_purged_at'));
        $this->assertNull(AccountDeletion::query()->where('user_id', $reported->id)->value('retention_purged_at'));
    }
}
