<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\MemberAccountLock;
use App\Services\Calls\CallService;
use App\Services\Presence\SessionEndPresence;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Rejects member API requests from accounts that are no longer active (suspended by an admin or
 * closed by the member). The current bearer token is revoked and any web session is invalidated,
 * so a status change takes effect immediately instead of when the credential expires. The member's ringing and
 * ongoing calls are ended (billing settled first) so a suspended account cannot keep a paid call alive.
 *
 * Exception: a LOCK SESSION (started by signing in while the account was not active, see MemberAccountLock) is not
 * revoked. It may call the few allowlisted routes (support chat, account read, sign out) and every other route answers
 * 403 `account_deactivated`, so the member can read why and contact the team. Any other session still gets the 401.
 */
final class EnsureActiveMember
{
    public const CODE = 'account_inactive';

    public const MESSAGE_KEY = 'errors.auth.account_inactive';

    public const DEACTIVATED_CODE = 'account_deactivated';

    public const DEACTIVATED_MESSAGE_KEY = 'errors.auth.account_deactivated';

    public function __construct(private readonly MemberAccountLock $lock) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // An in-memory model may not carry the column default; fall back to the stored value.
        $status = $user instanceof User
            ? ($user->status ?? User::query()->whereKey($user->getKey())->value('status'))
            : null;

        if ($user instanceof User && $status !== 'active') {
            if ($this->lock->isLockSession($request)) {
                return $this->lock->allowsDeactivated($request)
                    ? $next($request)
                    : response()->json(['message' => $this->deactivatedMessage(), 'code' => self::DEACTIVATED_CODE], 403);
            }

            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }
            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            $this->endCalls($user);
            // Her last session may just have ended: a girl is then no longer shown as online.
            app(SessionEndPresence::class)->afterSessionEnded($user);

            // `code` lets clients stop matching on the text; the message follows the request language.
            return response()->json(['message' => $this->message(), 'code' => self::CODE], 401);
        }

        return $next($request);
    }

    /** Clients show this text as is, so it is never a bare key (not synced yet, or a catalogue without it): English then. */
    private function message(): string
    {
        $message = __(self::MESSAGE_KEY);

        return is_string($message) && $message !== self::MESSAGE_KEY ? $message : 'Your account is not active.';
    }

    private function deactivatedMessage(): string
    {
        $message = __(self::DEACTIVATED_MESSAGE_KEY);

        return is_string($message) && $message !== self::DEACTIVATED_MESSAGE_KEY ? $message : 'Your account has been deactivated.';
    }

    /** Never lets a call-ending problem change the 401 answer. */
    private function endCalls(User $user): void
    {
        try {
            app(CallService::class)->endActiveCallsFor($user, 'ineligible');
        } catch (Throwable $exception) {
            Log::error('Could not end the calls of an inactive member.', ['user_id' => $user->getKey(), 'exception' => $exception::class]);
        }
    }
}
