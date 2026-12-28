<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ApiRoutes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Member features are for adults only: 403 `date_of_birth_required` until the member has a confirmed birth date, and
 * 403 `age_restricted` when that date shows under 18. Both share one allowlist.
 */
final class EnsureAdultMember
{
    public const REQUIRED_CODE = 'date_of_birth_required';

    public const RESTRICTED_CODE = 'age_restricted';

    public const WITHDRAWAL_HOLD_CODE = 'withdrawal_on_hold_age_review';

    /** Route names still open (exact names: a new route is closed until it is listed here). */
    private const ALLOWED_ROUTES = [
        'api.profile.date-of-birth.store',
        'api.support.requests.index',
        'api.support.requests.store',
        'api.support.requests.show',
        'api.support.messages.store',
        'api.support.requests.read',
        'api.account.deletion',
        'api.legal.acceptance.store',
        'api.host-terms.accept',
        // Safety: blocking, unblocking and reporting always work.
        'api.safety.blocked.index',
        'api.safety.blocked.store',
        'api.safety.blocked.destroy',
        'api.safety.reports.store',
        // Money already paid for stays visible and a payment already started can finish; no new order starts here
        // (play-purchases.store only verifies a purchase against a Play order this member created earlier).
        'api.wallet.show',
        'api.wallet.packages',
        'api.wallet.transactions',
        'api.wallet.orders.index',
        'api.wallet.orders.show',
        'api.wallet.orders.verify',
        'api.wallet.orders.failure',
        'api.wallet.play-purchases.store',
        // Host earnings stay visible; a new withdrawal waits for an adult birth date.
        'api.host.earnings.overview',
        'api.host.earnings.statistics',
        'api.host.earnings.chart',
        'api.host.earnings.transactions',
        'api.host.withdrawals.eligibility',
        'api.host.withdrawals.index',
        'api.host.withdrawals.cancel',
        'api.host.payout-account.show',
        'api.host.payout-account.store',
        // An ongoing call is never cut by this lock (same list as the Host Terms lock in EnsureVerifiedMember): it can be
        // kept alive and hung up. New calls stay locked; CallService::renewToken refuses a token for a call that is not
        // ongoing.
        'api.calls.show',
        'api.calls.heartbeat',
        'api.calls.end',
        'api.calls.token',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        $check = $user->ageCheck();
        if ($check === null || $this->allowed($request, $user)) {
            return $next($request);
        }

        if ($check === 'restricted' && ApiRoutes::canonicalName($request) === 'api.host.withdrawals.store') {
            return response()->json(['message' => __('errors.age_check.withdrawal_on_hold'), 'code' => self::WITHDRAWAL_HOLD_CODE], 403);
        }

        return $check === 'required'
            ? response()->json(['message' => __('errors.age_check.required'), 'code' => self::REQUIRED_CODE], 403)
            : response()->json(['message' => __('errors.age_check.restricted'), 'code' => self::RESTRICTED_CODE], 403);
    }

    private function allowed(Request $request, User $user): bool
    {
        $name = ApiRoutes::canonicalName($request);
        if (in_array($name, self::ALLOWED_ROUTES, true)) {
            return true;
        }

        // The member's own photo (header avatar); other members' photos stay closed.
        $photoOwner = $request->route()?->parameter('user');
        $photoOwner = $photoOwner instanceof User ? $photoOwner->getKey() : $photoOwner;

        return $name === 'api.website.home.profile-photo' && (string) $photoOwner === (string) $user->getKey();
    }
}
