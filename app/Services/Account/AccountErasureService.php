<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\AccountDeletion;
use App\Models\HostPayoutAccount;
use App\Models\Story;
use App\Models\StoryReport;
use App\Models\User;
use App\Models\UserReport;
use App\Models\WithdrawalPayoutDetails;
use App\Services\Auth\MemberSessionTerminator;
use App\Services\Notifications\NotificationPeople;
use App\Services\Safety\UserBlockService;
use App\Services\Stories\StoryPurger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Erases a deleted member's personal data, step by step. Each step is idempotent and recorded in
 * account_deletions.completed_steps, so a failed run continues where it stopped. Wallet balances and financial rows
 * are never changed or removed; reports and moderation records stay until the retention purge.
 */
final class AccountErasureService
{
    /** Order matters: `files` runs after every database reference is gone. */
    public const STEPS = [
        'tokens', 'social', 'stories', 'chat', 'support', 'notifications', 'profile',
        'financial_pii', 'referrals', 'identity', 'files', 'complete',
    ];

    public const DELETED_NAME = 'Deleted member';

    private const ERASED = 'erased';

    public function erase(int $userId): void
    {
        $deletion = AccountDeletion::query()->where('user_id', $userId)->first();
        if ($deletion === null || $deletion->status === AccountDeletion::STATUS_COMPLETED) {
            return;
        }
        $user = User::query()->findOrFail($userId);
        // Never erase anything of an account that is not a tombstone.
        if (! $user->isDeleted()) {
            throw new RuntimeException('account_erasure_refused: account is not deleted');
        }

        $deletion->forceFill(['status' => AccountDeletion::STATUS_ERASING, 'attempts' => $deletion->attempts + 1])->save();

        foreach (self::STEPS as $step) {
            $done = $deletion->completed_steps ?? [];
            if (in_array($step, $done, true)) {
                continue;
            }
            try {
                $deletion->forceFill(['current_step' => $step])->save();
                $this->run($step, $user, $deletion);
                $deletion->forceFill(['completed_steps' => [...$done, $step]])->save();
            } catch (Throwable $exception) {
                $code = Str::limit(class_basename($exception), 64, '');
                // A query, not the model: whatever the step left unsaved on it must not be written here.
                AccountDeletion::query()->whereKey($deletion->getKey())->update(['status' => AccountDeletion::STATUS_FAILED, 'last_error_code' => $code]);
                Log::error('Account erasure step failed.', ['user_id' => $userId, 'step' => $step, 'exception' => $code]);

                // The original is not chained: a query exception message can hold personal data.
                throw new RuntimeException("account_erasure_failed: {$step} ({$code})");
            }
        }

        $deletion->forceFill([
            'status' => AccountDeletion::STATUS_COMPLETED,
            'current_step' => null,
            'last_error_code' => null,
        ])->save();
    }

    private function run(string $step, User $user, AccountDeletion $deletion): void
    {
        $id = (int) $user->getKey();

        match ($step) {
            'tokens' => $this->tokens($user),
            'social' => $this->social($id),
            'stories' => $this->stories($id),
            'chat' => $this->chat($id),
            'support' => DB::table('support_conversations')->where('user_id', $id)->delete(),
            'notifications' => $this->notifications($id),
            'profile' => $this->profile($id),
            'financial_pii' => $this->financialPii($id, $this->keepsEvidence($deletion)),
            'referrals' => DB::table('referral_codes')->where('user_id', $id)
                ->update(['is_active' => false, 'disabled_reason' => 'account_deleted', 'updated_at' => now()]),
            'identity' => $this->identity($user, $this->keepsEvidence($deletion)),
            'files' => $this->files($id),
            'complete' => $deletion->forceFill(['reason' => null, 'erased_at' => now()])->save(),
        };
    }

    /** A hold or escalation placed after the deletion request, before this step runs, still keeps the fingerprints and risk signals. */
    private function keepsEvidence(AccountDeletion $deletion): bool
    {
        if (! $deletion->violation && DeletionEvidence::hasHold((int) $deletion->user_id)) {
            $deletion->forceFill(['violation' => true])->save();
        }

        return $deletion->violation;
    }

    private function tokens(User $user): void
    {
        app(MemberSessionTerminator::class)->revoke($user, announceToAudience: false);
        DB::table('push_devices')->where('user_id', $user->getKey())->delete();
    }

    private function social(int $id): void
    {
        DB::table('interests')->where(fn ($query) => $query->where('user_id', $id)->orWhere('target_user_id', $id))->delete();
        // Blocks other members placed on this member are their data: kept, so a blocked chat stays out of their list.
        DB::table('user_interactions')->where(fn ($query) => $query
            ->where('user_id', $id)
            ->orWhere(fn ($target) => $target->where('target_user_id', $id)
                ->whereNotIn('type', [UserBlockService::FULL, UserBlockService::CHAT])))
            ->delete();
        // Replies go with their parent comment (cascading key).
        foreach (['story_comments', 'story_reactions', 'story_views', 'community_posts'] as $table) {
            DB::table($table)->where('user_id', $id)->delete();
        }
    }

    private function stories(int $id): void
    {
        $purger = app(StoryPurger::class);
        Story::withTrashed()->where('user_id', $id)->chunkById(100, function ($stories) use ($purger): void {
            foreach ($stories as $story) {
                $purger->purge($story);
            }
        });
        // What is left was reported or hidden: kept for review until the retention purge, and never shown.
        DB::table('stories')->where('user_id', $id)->whereNull('hidden_at')
            ->update(['hidden_at' => now(), 'hidden_reason' => 'account_deleted', 'updated_at' => now()]);
    }

    private function chat(int $id): void
    {
        // Evidence: the text of the chats with the reporters of an unresolved serious, held or escalated report stays, and
        // for a member deleted while suspended by an administrator, with the reporters of every report not dismissed.
        // It is marked removed, so members see "Message removed"; the retention purge erases it.
        $reporters = $this->evidenceReporterIds($id);
        if ($reporters !== []) {
            DB::table('chat_messages')->where('sender_id', $id)->whereNull('removed_at')
                ->whereIn('conversation_id', DB::table('chat_conversations')
                    ->where(fn ($pair) => $pair->where('boy_user_id', $id)->whereIn('girl_user_id', $reporters))
                    ->orWhere(fn ($pair) => $pair->where('girl_user_id', $id)->whereIn('boy_user_id', $reporters))
                    ->select('id'))
                ->update(['removed_at' => now()]);
        }
        DB::table('chat_messages')->where('sender_id', $id)->whereNull('removed_at')
            ->chunkById(500, function ($messages): void {
                DB::table('chat_messages')->whereIn('id', $messages->pluck('id')->all())
                    ->update(['body' => '', 'removed_at' => now()]);
            });
    }

    /** @return list<int> */
    private function evidenceReporterIds(int $id): array
    {
        $suspended = DeletionEvidence::suspendedAtDeletion($id);
        $kept = static fn (Builder $report) => $suspended
            ? $report->where(fn (Builder $any) => $any->where('status', '!=', 'dismissed')->orWhere(fn (Builder $held) => $held->evidenceHold()))
            : $report->evidenceHold();

        return UserReport::query()->where($kept)->where('reported_user_id', $id)->pluck('reporter_user_id')
            ->concat(StoryReport::query()->where($kept)->whereHas('story', fn ($story) => $story->where('user_id', $id))->pluck('reporter_user_id'))
            ->filter()->map(static fn ($reporter): int => (int) $reporter)->unique()->values()->all();
    }

    private function notifications(int $id): void
    {
        DB::table('notification_deliveries')->where('user_id', $id)->delete();
        DB::table('user_notifications')->where('user_id', $id)->delete();
        // Other members' notifications about this member.
        DB::table('user_notifications')->where(function ($query) use ($id): void {
            foreach (NotificationPeople::PERSON_KEYS as $key) {
                $query->orWhere('data->'.$key, $id);
            }
        })->delete();
        foreach (['user_notification_overrides', 'member_presence_changes', 'call_history_clears'] as $table) {
            DB::table($table)->where('user_id', $id)->delete();
        }
        DB::table('notification_campaigns')->where('target_user_id', $id)->update(['target_user_id' => null]);
    }

    private function profile(int $id): void
    {
        DB::table('user_profiles')->where('user_id', $id)->update([
            'date_of_birth' => null,
            'city' => null,
            'occupation' => null,
            'bio' => null,
            'interests' => null,
            'signup_latitude' => null,
            'signup_longitude' => null,
            'signup_location_accuracy_m' => null,
            'notifications_enabled' => false,
            'promotional_notifications_enabled' => false,
            'offline_alerts_enabled' => false,
            'updated_at' => now(),
        ]);
    }

    private function financialPii(int $id, bool $violation): void
    {
        // Encrypted through the model casts; written with the query builder because withdrawal snapshots are immutable
        // through Eloquent and an Eloquent update would reset the payout account's verification status.
        $fields = ['account_holder_name' => self::ERASED, 'bank_name' => self::ERASED, 'account_number' => self::ERASED, 'ifsc_code' => self::ERASED];
        // Fraud fingerprints of a member banned for violations, or with held report evidence, stay until the retention purge.
        $fingerprints = $violation ? [] : ['account_fingerprint' => null, 'bank_fingerprint' => null];

        DB::table('withdrawal_payout_details')
            ->whereIn('withdrawal_request_id', DB::table('withdrawal_requests')->where('user_id', $id)->select('id'))
            ->update([...(new WithdrawalPayoutDetails)->forceFill($fields)->getAttributes(), ...$fingerprints, 'updated_at' => now()]);
        DB::table('host_payout_accounts')->where('user_id', $id)
            ->update([...(new HostPayoutAccount)->forceFill($fields)->getAttributes(), ...$fingerprints, 'updated_at' => now()]);

        DB::table('spotlight_bookings')->where('user_id', $id)->update(['user_name_snapshot' => self::DELETED_NAME]);
        DB::table('call_ratings')->where('rater_user_id', $id)->update(['comment' => null]);
    }

    private function identity(User $user, bool $violation): void
    {
        $id = (int) $user->getKey();
        $user->refresh()->forceFill([
            'name' => self::DELETED_NAME,
            'email' => null,
            'email_verified_at' => null,
            'password' => Str::random(40),
            'remember_token' => null,
            'public_id' => null,
            'profile_image_path' => null,
            'pending_profile_image_path' => null,
            'profile_image_moderation_reason' => null,
            'presence_status' => 'offline',
            'explore_visible' => false,
            'missed_call_streak' => 0,
            'missed_call_streak_callers' => null,
            'earnings_hold_reason' => null,
            'coin_spending_pause_reason' => null,
            'last_seen_at' => null,
        ])->save();

        // Consent evidence stays; the device details do not. Query builder: the model is append-only.
        DB::table('user_agreement_acceptances')->where('user_id', $id)->update(['ip_address' => null, 'user_agent' => null]);
        if (! $violation) {
            DB::table('user_risk_signals')->where('user_id', $id)->delete();
        }
    }

    private function files(int $id): void
    {
        $disk = Storage::disk('local');
        $directory = 'user-profile-images/'.$id;
        // Holds the photo, pending submissions and their size variants.
        $disk->deleteDirectory($directory);
        if ($disk->allFiles($directory) !== []) {
            throw new RuntimeException('profile_files_not_deleted');
        }
    }
}
