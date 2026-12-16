<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Events\MemberSessionEnded;
use App\Models\User;
use App\Services\Calls\CallService;
use App\Services\Presence\SessionEndPresence;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Signs a member out of every device: API tokens, web sessions, and a live push to open clients. */
final class MemberSessionTerminator
{
    /**
     * Deletes every Sanctum token and every database session row that is a web-guard login of this member.
     * Admin sessions share the `sessions` table and store the admin's id in `user_id`, so a row is deleted only
     * when its payload holds the web guard's login key for this member, never for the admin guard.
     */
    public function revoke(User $user, bool $announceToAudience = true): void
    {
        $user->tokens()->delete();

        if (config('session.driver') === 'database') {
            $this->deleteWebSessions($user);
        }

        // Every credential is gone: a girl who was online is no longer reachable, so she is shown offline.
        app(SessionEndPresence::class)->markOffline($user, $announceToAudience);
    }

    private function deleteWebSessions(User $user): void
    {
        $table = (string) config('session.table', 'sessions');
        $key = Auth::guard('web')->getName();
        $memberId = (int) $user->getKey();

        $ids = [];
        foreach (DB::table($table)->where('user_id', $memberId)->get(['id', 'payload']) as $row) {
            if ($this->loginId((string) $row->payload, $key) === $memberId) {
                $ids[] = $row->id;
            }
        }

        if ($ids !== []) {
            DB::table($table)->whereIn('id', $ids)->delete();
        }
    }

    /**
     * Admin action path: after the surrounding transaction commits, revokes all credentials, ends the member's
     * calls and tells open clients to sign out. Skipped when the change was reverted meanwhile. Never throws, so
     * the admin action cannot fail.
     */
    public function terminateAfterCommit(User $user, string $code): void
    {
        $userId = (int) $user->getKey();

        DB::afterCommit(function () use ($userId, $code): void {
            try {
                $member = User::query()->find($userId);
                if (! $member instanceof User || $this->reverted($member, $code)) {
                    return;
                }

                $this->revoke($member);

                try {
                    app(CallService::class)->endActiveCallsFor($member, 'ineligible');
                } catch (Throwable $exception) {
                    Log::error('Could not end the calls of a signed-out member.', ['user_id' => $userId, 'exception' => $exception::class]);
                }

                event(new MemberSessionEnded($userId, $code, $this->message($code)));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /** True when the member is active (or verified) again, so signing them out would be wrong. */
    private function reverted(User $member, string $code): bool
    {
        return $code === MemberSessionEnded::CODE_VERIFICATION_REMOVED
            ? (bool) $member->is_verified
            : $member->status === 'active';
    }

    /** The member id a session payload logged in through [$key], or null (other guard, unreadable payload). */
    private function loginId(string $payload, string $key): ?int
    {
        return MemberSessionPayload::memberId($payload, $key);
    }

    private function message(string $code): string
    {
        $key = $code === MemberSessionEnded::CODE_VERIFICATION_REMOVED
            ? 'errors.auth.verification_removed'
            : 'errors.auth.account_inactive';
        $fallback = $code === MemberSessionEnded::CODE_VERIFICATION_REMOVED
            ? 'Your account is no longer verified. Please sign in again.'
            : 'Your account is not active.';
        $text = __($key);

        return is_string($text) && $text !== $key ? $text : $fallback;
    }
}
