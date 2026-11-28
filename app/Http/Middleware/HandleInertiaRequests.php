<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\StoryReport;
use App\Models\SupportMessage;
use App\Models\User;
use App\Models\UserReport;
use App\Models\WithdrawalRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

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
            $permissions = $admin
                ? $admin->roles()->with('permissions:admin_permissions.id,slug')->get()
                    ->flatMap(static fn ($role) => $role->permissions->pluck('slug'))->unique()->values()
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

                return [
                    'userReports' => $canReviewReports
                        ? UserReport::query()->whereIn('status', ['open', 'under_review'])->count()
                        : null,
                    'storyReports' => $canReviewReports
                        ? StoryReport::query()->whereIn('status', ['open', 'under_review'])->count()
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
