<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Legal\MemberTermsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the routes where a member creates content or starts contact: 403 `terms_acceptance_required` until they accept the
 * current Terms of Service and Community Guidelines. Never put on wallet, account, safety, support or settings routes,
 * nor on the routes that keep an ongoing call alive or end it.
 */
final class EnsureMemberTermsAccepted
{
    public const CODE = 'terms_acceptance_required';

    public function __construct(private readonly MemberTermsService $terms) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && $this->terms->requiresAcceptance($user)) {
            return response()->json([
                'code' => self::CODE,
                'message' => __('legal.member_terms.required'),
                'member_terms' => $this->terms->status($user),
            ], 403);
        }

        return $next($request);
    }
}
