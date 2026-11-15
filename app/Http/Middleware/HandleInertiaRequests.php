<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\StoryReport;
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
        $admin = Auth::guard('admin')->user();
        $permissions = $admin
            ? $admin->roles()->with('permissions:admin_permissions.id,slug')->get()
                ->flatMap(static fn ($role) => $role->permissions->pluck('slug'))->unique()->values()
            : collect();
        $canReviewReports = $permissions->contains('reports.review');
        $canReviewWithdrawals = $permissions->contains('withdrawals.review');

        return [
            ...parent::share($request),
            'auth' => [
                'admin' => $admin ? [
                    'id' => $admin->getKey(),
                    'name' => $admin->name,
                    'email' => $admin->email,
                    'permissions' => $permissions,
                ] : null,
            ],
            'navigationCounts' => fn () => [
                'userReports' => $canReviewReports
                    ? UserReport::query()->whereIn('status', ['open', 'under_review'])->count()
                    : null,
                'storyReports' => $canReviewReports
                    ? StoryReport::query()->whereIn('status', ['open', 'under_review'])->count()
                    : null,
                'withdrawals' => $canReviewWithdrawals
                    ? WithdrawalRequest::query()->where('status', 'pending')->count()
                    : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
