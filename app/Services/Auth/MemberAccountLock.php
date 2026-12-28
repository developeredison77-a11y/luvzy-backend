<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Support\ApiRoutes;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The two "account locked" states a member can sign in to: `deactivated` (status is not active: suspended by an admin
 * or closed by the member) and `unverified` (an admin removed the verification). A locked member signs in and sees a
 * page that explains it and lets her contact support; every other member API answers 403 (EnsureActiveMember,
 * EnsureVerifiedMember).
 *
 * A deactivated member only reaches the API through a LOCK SESSION: a web session carrying {@see self::SESSION_KEY} or
 * a bearer token named {@see self::LOCKED_TOKEN_NAME}. Both are written server-side at sign-in, only when the member was
 * not active at that moment, so a session that predates the deactivation (or a forged one) still gets the 401
 * `account_inactive` and is revoked.
 */
final class MemberAccountLock
{
    public const DEACTIVATED = 'deactivated';

    public const UNVERIFIED = 'unverified';

    public const SESSION_KEY = 'member_lock_session';

    public const TOKEN_NAME = 'luvzy-mobile';

    public const LOCKED_TOKEN_NAME = 'luvzy-mobile-locked';

    /** Canonical paths a deactivated member may still call (mobile twins map onto these, see ApiRoutes). */
    private const DEACTIVATED_PATHS = [
        'api/v1/auth/me',
        'api/v1/auth/logout',
        'api/v1/app/auth/me',
        'api/v1/app/auth/logout',
        'api/broadcasting/auth',
    ];

    /** Route names a deactivated member may still call: the support chat and deleting her account. */
    private const DEACTIVATED_ROUTES = [
        'api.support.requests.index',
        'api.support.requests.store',
        'api.support.requests.show',
        'api.support.messages.store',
        'api.support.requests.read',
        'api.account.deletion',
    ];

    /** `deactivated`, `unverified` or null. Deactivated wins over unverified. */
    public function lockFor(User $user): ?string
    {
        if ($this->isDeactivated($user)) {
            return self::DEACTIVATED;
        }

        return $user->verificationRemovedByAdmin() ? self::UNVERIFIED : null;
    }

    /** Website sign-in: remembers (or forgets) that this session started while the account was not active. */
    public function markSession(Request $request, User $user): void
    {
        if (! $request->hasSession()) {
            return;
        }

        if ($this->isDeactivated($user)) {
            // Bound to this member's id, so a marker left by an earlier sign-in in the same browser never carries over.
            $request->session()->put(self::SESSION_KEY, (int) $user->getKey());
        } else {
            $request->session()->forget(self::SESSION_KEY);
        }
    }

    /** App sign-in: the token name carries the same marker. */
    public function tokenName(User $user): string
    {
        return $this->isDeactivated($user) ? self::LOCKED_TOKEN_NAME : self::TOKEN_NAME;
    }

    public function isLockSession(Request $request): bool
    {
        $user = $request->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;
        if ($token instanceof PersonalAccessToken) {
            return $token->name === self::LOCKED_TOKEN_NAME;
        }

        return $user instanceof User
            && $request->hasSession()
            && $request->session()->get(self::SESSION_KEY) === (int) $user->getKey();
    }

    /**
     * May a deactivated member call this route? Support chat, account deletion, her own account read, sign out and
     * realtime auth. Not her
     * own photo: HomeController::profilePhoto refuses a non-active viewer, so allowing the route would change nothing.
     */
    public function allowsDeactivated(Request $request): bool
    {
        if (in_array(ApiRoutes::canonicalPath($request), self::DEACTIVATED_PATHS, true)) {
            return true;
        }

        $name = ApiRoutes::canonicalName($request);
        if (in_array($name, self::DEACTIVATED_ROUTES, true)) {
            return true;
        }

        return false;
    }

    private function isDeactivated(User $user): bool
    {
        $status = $user->status ?? User::query()->whereKey($user->getKey())->value('status');

        return $status !== 'active';
    }
}
