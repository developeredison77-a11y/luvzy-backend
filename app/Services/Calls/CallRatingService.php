<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Events\MemberPageUpdated;
use App\Models\CallRating;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Notifications\MemberNotificationService;
use App\Services\Stories\StoryAccessService;
use App\Support\ChatContactDetailsGuard;
use App\Support\UgcTextGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The caller (boy) rates the host (girl) once per completed call: 1-5 stars with an optional short comment, or skips.
 * A skip is stored as a `skipped` row (no stars), so the app never asks again and the call cannot be rated afterwards.
 * Skipped rows are left out of every average and history. The unique call_session_id makes a repeat a 409.
 */
final class CallRatingService
{
    public const COMMENT_MAX = 300;

    /** A call can be rated for this long after it ended (also keeps old calls from producing a burst of notices). */
    public const WINDOW_HOURS = 72;

    /**
     * Whether the app should offer the rating prompt to this viewer for this call.
     *
     * @param  array<int,int>|null  $blockedPeerIds  peers the viewer has a block with in either direction, when the caller
     *                                               already queried them for the whole list (null: ask per call)
     */
    public function canRate(CallSession $call, User $viewer, ?array $blockedPeerIds = null): bool
    {
        if ((int) $call->caller_id !== (int) $viewer->getKey() || ! $this->isRateable($call) || ! $this->withinWindow($call) || $this->existing($call) !== null) {
            return false;
        }
        $call->loadMissing('callee');

        if ($call->callee === null) {
            return true;
        }
        if ($blockedPeerIds !== null) {
            return ! in_array((int) $call->callee->getKey(), $blockedPeerIds, true);
        }

        return ! app(StoryAccessService::class)->isBlockedEitherWay($viewer, $call->callee);
    }

    public function rate(User $user, CallSession $call, int $stars, ?string $comment): CallRating
    {
        // Who may rate is decided before the comment is looked at, so a stranger learns nothing from the comment checks.
        $this->assertMayRate($user, $call);
        $comment = $comment === null ? null : trim($comment);
        $comment = $comment === '' ? null : $comment;
        if ($comment !== null && ChatContactDetailsGuard::containsContactDetails($comment)) {
            throw ValidationException::withMessages(['comment' => __('errors.calls.rating_contact_details_blocked')]);
        }
        // The host reads this comment, so offers of paid meetings are refused here as in profile text and story comments.
        if ($comment !== null && UgcTextGuard::violation($comment) === UgcTextGuard::SOLICITATION) {
            throw ValidationException::withMessages(['comment' => __('ugc.solicitation')]);
        }

        $rating = $this->record($user, $call, ['stars' => $stars, 'comment' => $comment, 'skipped' => false]);
        $this->tellHost($call, $rating);

        return $rating;
    }

    public function skip(User $user, CallSession $call): CallRating
    {
        return $this->record($user, $call, ['stars' => null, 'comment' => null, 'skipped' => true]);
    }

    /** Participant (404), caller (403) and block (403, neutral message) checks. */
    public function assertMayRate(User $user, CallSession $call): void
    {
        if (! $call->isParticipant($user)) {
            throw CallException::notFound();
        }
        if ((int) $call->caller_id !== (int) $user->getKey()) {
            throw CallException::forbidden(__('errors.calls.rating_only_caller'));
        }
        $call->loadMissing('callee');
        if ($call->callee !== null && app(StoryAccessService::class)->isBlockedEitherWay($user, $call->callee)) {
            throw CallException::forbidden(__('errors.calls.rating_unavailable'));
        }
    }

    /** @param array{stars:int|null,comment:string|null,skipped:bool} $values */
    private function record(User $user, CallSession $call, array $values): CallRating
    {
        $this->assertMayRate($user, $call);

        try {
            return DB::transaction(function () use ($call, $user, $values): CallRating {
                $locked = CallSession::query()->lockForUpdate()->findOrFail($call->getKey());
                if (! $this->isRateable($locked)) {
                    throw CallException::conflict(__('errors.calls.rating_not_available'));
                }
                if (! $this->withinWindow($locked)) {
                    throw CallException::conflict(__('errors.calls.rating_window_closed'));
                }
                if (CallRating::query()->where('call_session_id', $locked->getKey())->exists()) {
                    throw CallException::conflict(__('errors.calls.rating_already_recorded'));
                }

                return CallRating::query()->create($values + [
                    'call_session_id' => $locked->getKey(),
                    'rater_user_id' => $user->getKey(),
                    'rated_user_id' => $locked->callee_id,
                ]);
            }, attempts: 3);
        } catch (QueryException $exception) {
            // A concurrent duplicate lost the unique(call_session_id) race.
            if (CallRating::query()->where('call_session_id', $call->getKey())->exists()) {
                throw CallException::conflict(__('errors.calls.rating_already_recorded'));
            }
            throw $exception;
        }
    }

    /**
     * Answered, ended and the host still exists. Never-answered calls (missed, rejected...) are not rated, and neither is a
     * call an administrator cut: the caller is not asked to rate a host for a call the host did not end. A refunded paid
     * call is not rated either, so a call whose charge was refunded cannot carry a rating (free calls stay rateable):
     * accepting a paid call charges minute 1, so an answered paid call with no billed minute is one whose charge the short
     * call refund returned. A late leave never refunds a call the caller already rated (CallBillingService).
     */
    private function isRateable(CallSession $call): bool
    {
        return $call->status === CallSession::STATUS_ENDED && $call->answered_at !== null && $call->callee_id !== null && $call->caller_id !== null
            && $call->end_reason !== CallService::END_REASON_ADMIN_ENDED
            && ! ($call->is_billable && (int) $call->billed_minutes < 1);
    }

    private function withinWindow(CallSession $call): bool
    {
        return $call->ended_at !== null && $call->ended_at->gt(now()->subHours(self::WINDOW_HOURS));
    }

    private function existing(CallSession $call): ?CallRating
    {
        $call->loadMissing('rating');

        return $call->rating;
    }

    /** In-app notice (once per call) and a refresh hint for her open apps. Never fails the committed rating. */
    private function tellHost(CallSession $call, CallRating $rating): void
    {
        if ($rating->rated_user_id === null) {
            return;
        }
        $hostId = (int) $rating->rated_user_id;
        $stars = (int) $rating->stars;

        DB::afterCommit(function () use ($call, $hostId, $stars): void {
            try {
                $name = (string) (User::query()->whereKey($call->caller_id)->value('name') ?? '');
                app(MemberNotificationService::class)->notifyKey(
                    $hostId,
                    'notifications.call_rated.title',
                    $name !== '' ? 'notifications.call_rated.message_from' : 'notifications.call_rated.message',
                    ['name' => $name, 'stars' => $stars === 1 ? '1 star' : $stars.' stars'],
                    'call.rated',
                    ['call_id' => $call->getKey(), 'stars' => $stars],
                    'call:'.$call->getKey().':rated',
                );
            } catch (Throwable $exception) {
                report($exception);
            }
            try {
                // 'earnings' is the resource her ratings page refreshes with; the app ignores unknown names.
                event(new MemberPageUpdated($hostId, ['earnings', 'notifications']));
            } catch (Throwable $exception) {
                Log::error('Call rating broadcast failed.', ['user_id' => $hostId, 'exception' => $exception::class]);
            }
        });
    }
}
