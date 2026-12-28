<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Story;
use App\Models\StoryReport;
use App\Models\SupportMessage;
use App\Models\User;
use App\Models\UserReport;
use App\Models\WithdrawalRequest;
use App\Services\Admin\AdminMfaService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function handle(Request $request, Closure $next)
    {
        // Admin pages (bank details, MFA secrets, recovery codes) are kept in the browser history encrypted; the key is dropped
        // on logout and after each MFA check (Inertia::clearHistory()), so the back button cannot reveal them afterwards.
        Inertia::encryptHistory($request->is('admin', 'admin/*'));

        return parent::handle($request, $next);
    }

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        // Resolved lazily (Inertia calls share() before the auth middleware runs, e.g. before a remember-me login stores
        // the session fingerprint) and memoized so every prop sees the same admin.
        $resolved = null;
        $context = static function () use ($request, &$resolved): array {
            if ($resolved !== null) {
                return $resolved;
            }
            $admin = Auth::guard('admin')->user();
            // Public pages (password reset) run without the session check; a stale or deactivated admin gets no identity.
            if ($admin && (! $admin->is_active || ! EnsureAdminSessionIsCurrent::sessionIsCurrent($request, $admin))) {
                $admin = null;
            }
            // Until MFA passes the identity is shared but no permissions, so no counts or navigation reach the page.
            $mfaPending = $admin && AdminMfaService::enforced() && ! app(AdminMfaService::class)->sessionVerified($request, $admin);
            $permissions = $admin && ! $mfaPending
                ? $admin->permissionSlugs()
                : collect();

            return $resolved = ['admin' => $admin, 'permissions' => $permissions];
        };

        return [
            ...parent::share($request),
            'auth' => static function () use ($context): array {
                ['admin' => $admin, 'permissions' => $permissions] = $context();

                return [
                    'admin' => $admin ? [
                        'id' => $admin->getKey(),
                        'name' => $admin->name,
                        'email' => $admin->email,
                        'permissions' => $permissions,
                    ] : null,
                ];
            },
            'navigationCounts' => static function () use ($context): array {
                $permissions = $context()['permissions'];
                $canReviewReports = $permissions->contains('reports.review');
                $canReviewWithdrawals = $permissions->contains('withdrawals.review');
                $canReviewProfilePhotos = $permissions->contains('users.profile.moderate');
                $canAnswerSupport = $permissions->contains('support.manage');
                $canReviewStories = $permissions->contains('stories.approve') || $permissions->contains('stories.reject');

                return [
                    'userReports' => $canReviewReports
                        ? UserReport::query()->where('is_sensitive', false)->whereIn('status', ['open', 'under_review'])->count()
                        : null,
                    'storyReports' => $canReviewReports
                        ? StoryReport::query()->where('is_sensitive', false)->whereIn('status', ['open', 'under_review'])->count()
                        : null,
                    'childSafetyReports' => $permissions->contains(UserReport::CHILD_SAFETY_PERMISSION)
                        ? UserReport::query()->sensitive()->whereIn('status', ['open', 'under_review'])->count()
                        : null,
                    // New stories wait for an admin; the badge counts the ones still pending.
                    'pendingStories' => $canReviewStories
                        ? Story::query()->where('status', 'pending')->count()
                        : null,
                    // Active hosts (girls) still waiting for an admin to verify them.
                    'pendingHostVerifications' => $permissions->contains('users.update')
                        ? User::query()->where('status', 'active')->where('is_verified', false)
                            ->whereHas('profile', fn ($profile) => $profile->where('account_type', 'girl'))->count()
                        : null,
                    'profileImageReviews' => $canReviewProfilePhotos
                        ? User::query()->whereNotNull('pending_profile_image_path')->count()
                        : null,
                    // Chats waiting for the team: the member wrote and nobody has opened or answered it yet.
                    'supportChats' => $canAnswerSupport
                        ? SupportMessage::query()->where('sender_type', SupportMessage::FROM_MEMBER)->whereNull('read_at')->distinct()->count('support_conversation_id')
                        : null,
                    'withdrawals' => $canReviewWithdrawals
                        ? WithdrawalRequest::query()->where('status', 'pending')->count()
                        : null,
                ];
            },
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
