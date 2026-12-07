<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Events\MemberPageUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminUserIndexRequest;
use App\Http\Requests\Admin\ExportUsersRequest;
use App\Http\Requests\Admin\ReorderUsersRequest;
use App\Http\Requests\Admin\UpdateUserCoinSpendingRequest;
use App\Http\Requests\Admin\UpdateUserEarningsHoldRequest;
use App\Http\Requests\Admin\UpdateUserExploreVisibilityRequest;
use App\Http\Requests\Admin\UpdateUserNotificationsRequest;
use App\Http\Requests\Admin\UpdateUserPresenceRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Requests\Admin\UpdateUserStatusRequest;
use App\Http\Requests\Admin\UpdateUserVerificationRequest;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\AdminMemberPageUpdates;
use App\Services\Admin\AdminUserDetailsService;
use App\Services\Admin\UserDisplayOrderService;
use App\Services\Admin\UserPresenceService;
use App\Services\Admin\UserProfileUpdateService;
use App\Services\Admin\UserStatusService;
use App\Services\Calls\CallService;
use App\Services\Legal\HostTermsService;
use App\Services\Notifications\MemberNotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class UserController extends Controller
{
    public function index(AdminUserIndexRequest $request): Response
    {
        return $this->renderList($request, 'users');
    }

    /** Hosts: the same user review list, narrowed to girl accounts with live presence and account status. */
    public function hosts(AdminUserIndexRequest $request): Response
    {
        return $this->renderList($request, 'hosts');
    }

    private function renderList(AdminUserIndexRequest $request, string $mode): Response
    {
        $filters = $request->filters();
        if ($mode === 'hosts') {
            $filters['account_type'] = 'girl';
        }
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();

        $query = $this->userQuery($filters, $from, $to);

        $sortColumns = ['created_at' => 'users.created_at', 'name' => 'users.name', 'status' => 'users.status', 'order_number' => 'users.order_number'];
        $sort = $filters['sort'] ?? null;
        $direction = $filters['direction'] ?? ($sort === 'order_number' ? 'asc' : 'desc');
        $canViewProfileImages = $request->user('admin')?->hasPermission('users.profile.view') ?? false;
        $canReorderUsers = $request->user('admin')?->hasPermission('users.update') ?? false;
        $usersQuery = clone $query;
        if ($sort === null) {
            // Default: the newest accounts first.
            $usersQuery->orderByDesc('users.id');
        } else {
            // `order_number` is the display order members see on the website; it is the view where rows can be moved.
            $usersQuery->orderBy($sortColumns[$sort], $direction)->orderBy('users.id');
        }
        $users = $usersQuery
            ->paginate((int) ($filters['per_page'] ?? 10))
            ->withQueryString()
            ->through(static fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name ?: 'Unnamed user',
                'accountType' => $user->profile?->account_type,
                'profileImageUrl' => $canViewProfileImages && $user->profile_image_path !== null
                    ? route('admin.users.profile-image', $user)
                    : null,
                'status' => $user->status,
                'presenceStatus' => $user->profile?->account_type === 'boy' ? 'online' : $user->presence_status,
                'isVerified' => $user->is_verified,
            ]);

        $isUnfilteredManualOrder = $canReorderUsers
            && $sort === 'order_number'
            && $direction === 'asc'
            && ! ($filters['search'] ?? null)
            && ! ($filters['status'] ?? null)
            && ! ($filters['account_type'] ?? null)
            && ! ($filters['from'] ?? null)
            && ! ($filters['to'] ?? null);
        $ordering = ['previousUserId' => null, 'nextUserId' => null];
        if ($isUnfilteredManualOrder && $users->firstItem() !== null) {
            $orderedUsers = User::query()->orderBy('order_number')->orderBy('id');
            if ($users->firstItem() > 1) {
                $previousUserId = (clone $orderedUsers)->offset($users->firstItem() - 2)->value('id');
                $ordering['previousUserId'] = $previousUserId === null ? null : (int) $previousUserId;
            }
            if ($users->lastItem() < $users->total()) {
                $nextUserId = (clone $orderedUsers)->offset($users->lastItem())->value('id');
                $ordering['nextUserId'] = $nextUserId === null ? null : (int) $nextUserId;
            }
        }

        $summaryQuery = clone $query;
        $summaryQuery->reorder();
        $summary = [
            'matchingUsers' => (clone $summaryQuery)->count('users.id'),
            // The Hosts list counts girl accounts only; an account with no profile record has no type, so it is not a host.
            'newUsers' => User::query()->whereBetween('created_at', [$from, $to])
                ->when($mode === 'hosts', fn ($builder) => $builder->whereHas('profile', fn ($profile) => $profile->where('account_type', 'girl')))
                ->count(),
            'suspendedUsers' => (clone $summaryQuery)->where('users.status', 'suspended')->count('users.id'),
            'profilesMissing' => $mode === 'hosts' ? 0 : User::query()->whereDoesntHave('profile')->count(),
        ];

        $registrationCounts = User::query()
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->whereBetween('created_at', [$from, $to])
            ->when($filters['account_type'] ?? null, fn ($builder, string $type) => $builder->whereHas('profile', fn ($profile) => $profile->where('account_type', $type)))
            ->groupBy('day')->pluck('total', 'day');
        $trend = [];
        for ($date = $from->copy()->startOfDay(); $date->lte($to->copy()->startOfDay()); $date->addDay()) {
            $key = $date->toDateString();
            $trend[] = ['date' => $key, 'registrations' => (int) ($registrationCounts[$key] ?? 0)];
        }

        $segments = (clone $query)
            ->reorder()
            ->leftJoin('user_profiles as segment_profiles', 'segment_profiles.user_id', '=', 'users.id')
            ->toBase()
            ->select([])
            ->selectRaw("COALESCE(segment_profiles.account_type, 'not_set') as segment, COUNT(DISTINCT users.id) as total")
            ->groupBy('segment')->pluck('total', 'segment')
            ->map(static fn ($count, $segment): array => ['segment' => $segment, 'count' => (int) $count])->values();

        $coverageRow = (clone $query)
            ->reorder()
            ->leftJoin('user_profiles as coverage_profiles', 'coverage_profiles.user_id', '=', 'users.id')
            ->toBase()
            ->select([])
            ->selectRaw('COUNT(DISTINCT users.id) AS population')
            ->selectRaw('COUNT(DISTINCT CASE WHEN coverage_profiles.user_id IS NOT NULL THEN users.id END) AS profile_record')
            ->selectRaw("COUNT(DISTINCT CASE WHEN NULLIF(TRIM(coverage_profiles.account_type), '') IS NOT NULL THEN users.id END) AS account_type")
            ->selectRaw('COUNT(DISTINCT CASE WHEN coverage_profiles.date_of_birth IS NOT NULL THEN users.id END) AS date_of_birth')
            ->selectRaw("COUNT(DISTINCT CASE WHEN NULLIF(TRIM(coverage_profiles.city), '') IS NOT NULL THEN users.id END) AS city")
            ->selectRaw("COUNT(DISTINCT CASE WHEN NULLIF(TRIM(coverage_profiles.occupation), '') IS NOT NULL THEN users.id END) AS occupation")
            ->selectRaw("COUNT(DISTINCT CASE WHEN NULLIF(TRIM(coverage_profiles.bio), '') IS NOT NULL THEN users.id END) AS bio")
            ->first();

        $profileCoverage = collect(['population', 'profile_record', 'account_type', 'date_of_birth', 'city', 'occupation', 'bio'])
            ->mapWithKeys(static fn (string $field): array => [$field => (int) ($coverageRow->{$field} ?? 0)])
            ->all();

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'ordering' => $ordering,
            'filters' => $filters,
            'mode' => $mode,
            'analytics' => [
                'summary' => $summary,
                'trend' => $trend,
                'accountTypes' => $segments,
                'profileCoverage' => $profileCoverage,
                'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            ],
            'can' => [
                'suspend' => $request->user('admin')?->hasPermission('users.suspend') ?? false,
                'managePresence' => $request->user('admin')?->hasPermission('users.update') ?? false,
                'manageVerification' => $request->user('admin')?->hasPermission('users.update') ?? false,
                'reorderUsers' => $mode === 'users' && $canReorderUsers,
                'viewProfileImages' => $canViewProfileImages,
                'edit' => ($request->user('admin')?->hasPermission('users.update') ?? false)
                    && ($request->user('admin')?->hasPermission('users.profile.view') ?? false),
                'export' => $request->user('admin')?->hasPermission('exports.create') ?? false,
            ],
        ]);
    }

    public function export(ExportUsersRequest $request, AdminAuditService $audit): StreamedResponse
    {
        $filters = $request->filters();
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $sortColumns = ['created_at' => 'users.created_at', 'name' => 'users.name', 'status' => 'users.status', 'order_number' => 'users.order_number'];
        $sort = $filters['sort'] ?? 'created_at';
        $users = $this->userQuery($filters, $from, $to)
            ->orderBy($sortColumns[$sort], $filters['direction'] ?? ($sort === 'order_number' ? 'asc' : 'desc'))
            ->orderByDesc('users.id')
            ->limit(5001)
            ->get();

        abort_if($users->count() > 5000, 413, 'Narrow the filters to export at most 5,000 user rows.');

        $audit->record(
            $request,
            'users.export',
            'succeeded',
            $request->user('admin'),
            User::class,
            null,
            $request->string('reason')->trim()->toString(),
            null,
            ['row_count' => $users->count()],
        );

        return response()->streamDownload(static function () use ($users): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['user_id', 'name', 'account_type', 'status', 'registered_at'], ',', '"', '\\', "\r\n");
            foreach ($users as $user) {
                fputcsv($output, [
                    $user->id,
                    self::csvSafeText($user->name ?: 'Unnamed user'),
                    $user->profile?->account_type ?? '',
                    $user->status,
                    $user->created_at?->toISOString() ?? '',
                ], ',', '"', '\\', "\r\n");
            }
            fclose($output);
        }, 'luvzy-users-'.now()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function userQuery(array $filters, Carbon $from, Carbon $to): Builder
    {
        return User::query()
            ->select(['users.id', 'users.name', 'users.profile_image_path', 'users.status', 'users.presence_status', 'users.created_at', 'users.is_verified'])
            ->with('profile:id,user_id,account_type')
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $pattern = '%'.$term.'%';
                $builder->where(static fn ($nested) => $nested
                    ->where('users.name', 'like', $pattern)
                    ->orWhere('users.email', 'like', $pattern));
            })
            ->when($filters['status'] ?? null, fn ($builder, string $status) => $builder->where('users.status', $status))
            ->when($filters['account_type'] ?? null, fn ($builder, string $type) => $builder->whereHas('profile', fn ($profile) => $profile->where('account_type', $type)))
            ->when($filters['presence'] ?? null, fn ($builder, string $presence) => $presence === 'online' ? $builder->where('users.presence_status', 'online') : $builder->where(fn ($query) => $query->whereNull('users.presence_status')->orWhere('users.presence_status', '!=', 'online')))
            ->when($filters['from'] ?? null, fn ($builder) => $builder->where('users.created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($builder) => $builder->where('users.created_at', '<=', $to));
    }

    private static function csvSafeText(string $value): string
    {
        return preg_match('/^[\x00-\x20]*[=+\-@]/u', $value) === 1 ? "'".$value : $value;
    }

    public function show(AdminUserIndexRequest $request, User $user, AdminUserDetailsService $details): Response
    {
        $admin = Auth::guard('admin')->user();
        $user->load(['profile:id,user_id,account_type,date_of_birth,city,occupation,bio,interests,notifications_enabled', 'hostCallPlan']);
        $user->load(['statusHistories' => fn ($query) => $query->with('actor:id,name')->limit(10)]);

        return Inertia::render('Admin/Users/Show', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name ?: 'Unnamed user',
                'profileImageUrl' => $admin?->hasPermission('users.profile.view') && $user->profile_image_path !== null
                    ? route('admin.users.profile-image', $user)
                    : null,
                'status' => $user->status,
                'createdAt' => $user->created_at?->toISOString(),
                'contact' => $admin?->hasPermission('users.contact.view') ? ['email' => $user->email] : null,
                'profile' => $admin?->hasPermission('users.profile.view') && $user->profile ? [
                    'accountType' => $user->profile->account_type,
                    'city' => $user->profile->city,
                    'occupation' => $user->profile->occupation,
                ] : null,
                'statusHistory' => $user->statusHistories->map(static fn ($history): array => [
                    'from' => $history->from_status,
                    'to' => $history->to_status,
                    'reason' => $history->reason,
                    'actor' => $history->actor?->name ?? 'Administrator removed',
                    'createdAt' => $history->created_at?->toISOString(),
                ])->values(),
            ],
            'details' => $details->details($user, $admin),
            'filters' => $request->filters(),
            'can' => [
                'suspend' => $admin?->hasPermission('users.suspend') ?? false,
                'managePresence' => $admin?->hasPermission('users.update') ?? false,
                'manageVerification' => $admin?->hasPermission('users.update') ?? false,
                'manageNotifications' => $admin?->hasPermission('users.update') ?? false,
                'manageExploreVisibility' => $admin?->hasPermission('users.update') ?? false,
                'manageEarningsHold' => $admin?->hasPermission('withdrawals.approve') ?? false,
                'manageCoinSpending' => $admin?->hasPermission('wallets.adjust') ?? false,
                'edit' => ($admin?->hasPermission('users.update') ?? false)
                    && ($admin?->hasPermission('users.profile.view') ?? false),
            ],
        ]);
    }

    public function edit(AdminUserIndexRequest $request, User $user): Response
    {
        $user->load(['profile:id,user_id,account_type,date_of_birth,city,occupation,bio', 'hostCallPlan']);
        $plans = HostCallPlan::query()
            ->where(function ($query) use ($user): void {
                $query->where('is_active', true);
                if ($user->host_call_plan_id !== null) {
                    $query->orWhere('id', $user->host_call_plan_id);
                }
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $defaultPlanId = HostCallPlan::query()->where('is_active', true)->where('is_default', true)->value('id');

        return Inertia::render('Admin/Users/Edit', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'phoneNumber' => Auth::guard('admin')->user()?->hasPermission('users.contact.view') ? $user->phone_number : null,
                'canManageContact' => Auth::guard('admin')->user()?->hasPermission('users.contact.view') ?? false,
                'videoCallEnabled' => $user->video_call_enabled,
                'audioCallEnabled' => $user->audio_call_enabled,
                'chatEnabled' => $user->chat_enabled,
                'isPaidHost' => $user->is_paid_host,
                'hostCallPlanId' => $user->host_call_plan_id === null ? null : (int) $user->host_call_plan_id,
                'defaultHostCallPlanId' => $defaultPlanId === null ? null : (int) $defaultPlanId,
                'hostCallPlan' => $user->hostCallPlan ? [
                    'id' => $user->hostCallPlan->id,
                    'name' => $user->hostCallPlan->name,
                    'chatMessageLimit' => $user->hostCallPlan->chat_message_limit,
                    'chatCoinsPerPackage' => $user->hostCallPlan->chat_coins_per_package,
                    'audioCoinsPerMinute' => $user->hostCallPlan->audio_coins_per_minute,
                    'videoCoinsPerMinute' => $user->hostCallPlan->video_coins_per_minute,
                    'commissionPercentage' => $user->hostCallPlan->commission_percentage,
                    'isActive' => $user->hostCallPlan->is_active,
                ] : null,
                'hostCallPlans' => $plans->map(fn (HostCallPlan $plan): array => [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'chatMessageLimit' => $plan->chat_message_limit,
                    'chatCoinsPerPackage' => $plan->chat_coins_per_package,
                    'audioCoinsPerMinute' => $plan->audio_coins_per_minute,
                    'videoCoinsPerMinute' => $plan->video_coins_per_minute,
                    'commissionPercentage' => $plan->commission_percentage,
                    'isActive' => $plan->is_active,
                ])->values(),
                'profileImageUrl' => $user->profile_image_path !== null
                    ? route('admin.users.profile-image', $user)
                    : null,
                // Listing position on the website (lower first; unique) and the next position nobody uses.
                'displayPosition' => (int) $user->order_number,
                'nextFreePosition' => app(UserDisplayOrderService::class)->nextFreePosition(),
                'profile' => [
                    'accountType' => $user->profile?->account_type ?? '',
                    'dateOfBirth' => $user->profile?->date_of_birth?->toDateString() ?? '',
                    'city' => $user->profile?->city ?? '',
                    'occupation' => $user->profile?->occupation ?? '',
                    'bio' => $user->profile?->bio ?? '',
                ],
            ],
            'filters' => $request->filters(),
        ]);
    }

    public function update(UpdateUserRequest $request, User $user, UserProfileUpdateService $service): RedirectResponse
    {
        $validated = $request->validated();
        $orderService = app(UserDisplayOrderService::class);
        $movesPosition = isset($validated['display_position']) && (int) $validated['display_position'] !== (int) $user->order_number;
        $service->update(
            $request,
            $request->user('admin'),
            $user,
            array_merge(
                ['name' => $validated['name']],
                array_intersect_key($validated, array_flip(['phone_number', 'host_call_plan_id', 'video_call_enabled', 'audio_call_enabled', 'chat_enabled', 'is_paid_host', 'account_type', 'date_of_birth', 'city', 'occupation', 'bio'])),
            ),
            $validated['reason'],
            $request->file('profile_image'),
            allowUnchanged: $movesPosition,
        );
        if ($movesPosition) {
            $orderService->setPosition($request, $request->user('admin'), $user, (int) $validated['display_position'], $validated['reason']);
        }

        $filters = array_intersect_key($request->query(), array_flip(['search', 'status', 'account_type', 'from', 'to', 'sort', 'direction', 'per_page']));
        $url = route('admin.users.show', $user->getKey());
        if ($filters !== []) {
            $url .= '?'.http_build_query($filters);
        }

        return redirect()->to($url)->with('success', 'User details updated and recorded.');
    }

    public function profileImage(Request $request, User $user, AdminAuditService $audit): StreamedResponse
    {
        abort_unless($request->user('admin')?->hasPermission('users.profile.view') === true, 403);

        $path = $user->profile_image_path;
        abort_unless(is_string($path) && str_starts_with($path, 'user-profile-images/'.$user->getKey().'/'), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        $mimeType = $disk->mimeType($path);
        abort_unless(in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        $audit->record(
            $request,
            'users.profile_image_viewed',
            'succeeded',
            $request->user('admin'),
            User::class,
            $user->getKey(),
            null,
            null,
            ['fields' => ['profile_image']],
        );

        return $disk->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    public function updateStatus(UpdateUserStatusRequest $request, User $user, UserStatusService $service): RedirectResponse
    {
        $service->update(
            $request,
            $request->user('admin'),
            $user,
            $request->string('status')->toString(),
            $request->string('reason')->trim()->toString(),
        );

        return back()->with('success', 'User status updated and recorded.');
    }

    public function updatePresence(UpdateUserPresenceRequest $request, User $user, UserPresenceService $service): RedirectResponse
    {
        $validated = $request->validated();
        $service->update(
            $request,
            $request->user('admin'),
            $user,
            $validated['presence'],
            $validated['reason'],
        );

        return back()->with('success', 'Manual user presence updated and recorded.');
    }

    public function updateVerification(UpdateUserVerificationRequest $request, User $user, AdminAuditService $audit): RedirectResponse
    {
        $validated = $request->validated();
        $next = (bool) $validated['is_verified'];

        $changed = DB::transaction(function () use ($request, $user, $audit, $next, $validated): ?User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $before = (bool) $locked->is_verified;
            if ($before === $next) {
                return null;
            }

            $locked->loadMissing('profile');
            // A girl is verified only after she accepted the current Host Terms (revoking is always allowed).
            $hostTerms = app(HostTermsService::class);
            if ($next && $hostTerms->requiresAcceptance($locked)) {
                throw ValidationException::withMessages([
                    'is_verified' => "She must accept the current Host Terms & Conditions (version {$hostTerms->currentVersion()}) before her profile can be verified.",
                ]);
            }
            $locked->forceFill(['is_verified' => $next])->save();
            $audit->record(
                $request,
                'users.verification_changed',
                'succeeded',
                $request->user('admin'),
                User::class,
                $locked->getKey(),
                $validated['reason'],
                ['is_verified' => $before],
                ['is_verified' => $next],
            );

            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes(
                $locked->profile?->account_type,
                $locked->profile?->account_type,
            );
            // The member's own pages: a girl's waiting page opens Home as soon as she is verified, and a girl whose
            // verification is removed is sent back to it.
            event(new MemberPageUpdated((int) $locked->getKey(), ['account']));

            return $locked;
        });

        if ($changed !== null && mb_strtolower(trim((string) $changed->profile?->account_type)) === 'girl') {
            if ($next) {
                app(MemberNotificationService::class)->notifyKey(
                    $changed,
                    'notifications.profile_verified.title',
                    'notifications.profile_verified.message',
                    [],
                    'account.verified',
                    ['path' => '/home'],
                );
            } else {
                // Without verification she cannot take part in calls: end any ringing or ongoing call (billing settled).
                try {
                    app(CallService::class)->endActiveCallsFor($changed, 'ineligible');
                } catch (Throwable $exception) {
                    Log::error('Could not end the calls of a member whose verification was removed.', ['user_id' => $changed->getKey(), 'exception' => $exception::class]);
                }
            }
        }

        return back()->with('success', 'User verification status updated and recorded.');
    }

    /** Turns a member's in-app notifications switch (Settings) on or off; their Settings page updates live. */
    public function updateNotifications(UpdateUserNotificationsRequest $request, User $user, AdminAuditService $audit): RedirectResponse
    {
        $validated = $request->validated();
        $next = (bool) $validated['notifications_enabled'];

        DB::transaction(function () use ($request, $user, $audit, $next, $validated): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $profile = $locked->profile()->firstOrCreate([], ['account_type' => null]);
            // A row created just now has no attribute loaded yet: the column default (on) applies.
            $before = (bool) ($profile->notifications_enabled ?? true);
            if ($before === $next) {
                return;
            }

            $profile->forceFill(['notifications_enabled' => $next])->save();
            $audit->record($request, 'users.notifications_changed', 'succeeded', $request->user('admin'), User::class, $locked->getKey(), $validated['reason'], ['notifications_enabled' => $before], ['notifications_enabled' => $next]);
            event(new MemberPageUpdated((int) $locked->getKey(), ['account', 'notifications']));
        });

        return back()->with('success', $next ? 'In-app notifications turned on and recorded.' : 'In-app notifications turned off and recorded.');
    }

    /** Pause or resume a member's coin spending (chat packs, Spotlight, calls); paused automatically by a chargeback. */
    public function updateCoinSpending(UpdateUserCoinSpendingRequest $request, User $user, AdminAuditService $audit): RedirectResponse
    {
        $validated = $request->validated();
        $pause = (bool) $validated['coin_spending_paused'];

        DB::transaction(function () use ($request, $user, $audit, $pause, $validated): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            if (($locked->coin_spending_paused_at !== null) === $pause) {
                return;
            }
            $before = ['coin_spending_paused_at' => $locked->coin_spending_paused_at?->toISOString(), 'coin_spending_pause_reason' => $locked->coin_spending_pause_reason];
            $locked->forceFill($pause
                ? ['coin_spending_paused_at' => now(), 'coin_spending_pause_reason' => mb_substr((string) $validated['reason'], 0, 255)]
                : ['coin_spending_paused_at' => null, 'coin_spending_pause_reason' => null])->save();
            $audit->record($request, $pause ? 'users.coin_spending_paused' : 'users.coin_spending_resumed', 'succeeded', $request->user('admin'), User::class, $locked->getKey(), $validated['reason'], $before, ['coin_spending_paused_at' => $locked->coin_spending_paused_at?->toISOString()]);
            event(new MemberPageUpdated((int) $locked->getKey(), ['wallet', 'chat']));
            if (! $pause) {
                $resumedId = (int) $locked->getKey();
                DB::afterCommit(static fn () => app(CallService::class)->refreshCallsAfterCoinsAvailable($resumedId));
            }
        });

        return back()->with('success', $pause ? 'Coin spending paused and recorded.' : 'Coin spending resumed and recorded.');
    }

    /** Hold or release a host's earnings (withdrawals pause while held); placed automatically after refunds/chargebacks. */
    public function updateEarningsHold(UpdateUserEarningsHoldRequest $request, User $user, AdminAuditService $audit): RedirectResponse
    {
        $validated = $request->validated();
        $hold = (bool) $validated['earnings_held'];

        DB::transaction(function () use ($request, $user, $audit, $hold, $validated): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $before = ['earnings_held_at' => $locked->earnings_held_at?->toISOString(), 'earnings_hold_reason' => $locked->earnings_hold_reason];
            if (($locked->earnings_held_at !== null) === $hold) {
                return;
            }
            $locked->forceFill($hold
                ? ['earnings_held_at' => now(), 'earnings_hold_reason' => mb_substr((string) $validated['reason'], 0, 255)]
                : ['earnings_held_at' => null, 'earnings_hold_reason' => null])->save();
            $audit->record($request, $hold ? 'users.earnings_held' : 'users.earnings_hold_released', 'succeeded', $request->user('admin'), User::class, $locked->getKey(), $validated['reason'], $before, ['earnings_held_at' => $locked->earnings_held_at?->toISOString(), 'earnings_hold_reason' => $locked->earnings_hold_reason]);
            event(new MemberPageUpdated((int) $locked->getKey(), ['earnings']));
        });

        return back()->with('success', $hold ? 'Earnings put on hold and recorded.' : 'Earnings hold released and recorded.');
    }

    /** Lists or hides a member in Explore, Home's Active list and random calls; open lists update live. */
    public function updateExploreVisibility(UpdateUserExploreVisibilityRequest $request, User $user, AdminAuditService $audit): RedirectResponse
    {
        $validated = $request->validated();
        $next = (bool) $validated['explore_visible'];

        DB::transaction(function () use ($request, $user, $audit, $next, $validated): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $before = (bool) $locked->explore_visible;
            if ($before === $next) {
                return;
            }

            $locked->loadMissing('profile');
            $locked->forceFill(['explore_visible' => $next])->save();
            $audit->record($request, 'users.explore_visibility_changed', 'succeeded', $request->user('admin'), User::class, $locked->getKey(), $validated['reason'], ['explore_visible' => $before], ['explore_visible' => $next]);
            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes($locked->profile?->account_type, $locked->profile?->account_type);
            event(new MemberPageUpdated((int) $locked->getKey(), ['account', 'profile', 'home']));
        });

        return back()->with('success', $next ? 'Member shown in Explore again and recorded.' : 'Member hidden from Explore and recorded.');
    }

    public function reorder(ReorderUsersRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $userId = (int) $request->validated('user_id');
        $targetId = (int) $request->validated('target_id');
        $placement = $request->validated('placement');

        $reordered = DB::transaction(function () use ($request, $audit, $userId, $targetId, $placement): bool {
            $users = User::query()
                ->orderBy('order_number')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'order_number']);

            $orderedIds = $users->map(static fn (User $user): int => (int) $user->id)->all();
            $userIndex = array_search($userId, $orderedIds, true);
            $targetIndex = array_search($targetId, $orderedIds, true);
            if ($userIndex === false || $targetIndex === false) {
                return false;
            }

            $previousOrder = $userIndex + 1;
            array_splice($orderedIds, $userIndex, 1);
            $targetIndex = array_search($targetId, $orderedIds, true);
            array_splice($orderedIds, $targetIndex + ($placement === 'after' ? 1 : 0), 0, [$userId]);
            $newOrder = array_search($userId, $orderedIds, true) + 1;

            foreach (array_chunk($orderedIds, 500, true) as $chunk) {
                $case = 'CASE id '.collect($chunk)
                    ->map(static fn (int $id, int $position): string => 'WHEN '.$id.' THEN '.($position + 1))
                    ->implode(' ').' END';
                DB::table('users')->whereIn('id', $chunk)->update(['order_number' => DB::raw($case)]);
            }

            $audit->record(
                $request,
                'users.reordered',
                'succeeded',
                $request->user('admin'),
                User::class,
                $userId,
                'Reordered the admin users list.',
                ['position' => $previousOrder],
                ['position' => $newOrder, 'target_user_id' => $targetId, 'placement' => $placement],
            );

            return true;
        });

        if (! $reordered) {
            return back()->with('error', 'The user list changed. Refresh the page and try again.');
        }

        app(AdminMemberPageUpdates::class)->broadcastForAccountTypes('boy', 'girl');

        return back()->with('success', 'User order updated.');
    }
}
