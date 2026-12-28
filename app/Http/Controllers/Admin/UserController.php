<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Events\AdminUsersUpdated;
use App\Events\MemberPageUpdated;
use App\Events\MemberSessionEnded;
use App\Exceptions\Admin\StaleMemberEditException;
use App\Http\Controllers\Admin\Concerns\RefusesDeletedMembers;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireRecentAdminMfa;
use App\Http\Requests\Admin\AdminUserIndexRequest;
use App\Http\Requests\Admin\ConfirmUserDateOfBirthRequest;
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
use App\Models\AdminUser;
use App\Models\CallRating;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\AdminMemberPageUpdates;
use App\Services\Admin\AdminUserDetailsService;
use App\Services\Admin\UserDisplayOrderService;
use App\Services\Admin\UserPresenceService;
use App\Services\Admin\UserProfileUpdateService;
use App\Services\Admin\UserStatusService;
use App\Services\Admin\WithdrawalRiskPresenter;
use App\Services\Auth\MemberSessionTerminator;
use App\Services\Calls\CallService;
use App\Services\Legal\HostTermsService;
use App\Services\Notifications\AutomaticNotificationDispatcher;
use App\Services\Notifications\AutomaticNotificationKeys;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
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
    use RefusesDeletedMembers;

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
        // The page scope (Hosts = girls, Users = everyone else) is applied by the server, never by a filter: Hosts drops
        // account_type entirely, Users drops only the girl value (girls are managed on Hosts).
        if ($mode === 'hosts' || ($filters['account_type'] ?? null) === 'girl') {
            unset($filters['account_type']);
        }
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();

        $query = $this->userQuery($filters, $from, $to, $mode);

        $sortColumns = ['created_at' => 'users.created_at', 'name' => 'users.name', 'status' => 'users.status', 'order_number' => 'users.order_number'];
        // Default: the website listing position, the view where admins move members (drag or arrows).
        // Hosts default to newest registration first.
        $sort = $filters['sort'] ?? ($mode === 'hosts' ? 'created_at' : 'order_number');
        $direction = $filters['direction'] ?? ($sort === 'order_number' ? 'asc' : 'desc');
        $canViewProfileImages = $request->user('admin')?->hasPermission('users.profile.view') ?? false;
        $canReorderUsers = $request->user('admin')?->hasPermission('users.update') ?? false;
        // Host ratings sit with the calls data, so they need calls.view (as on the member detail page).
        $showRatings = $mode === 'hosts' && ($request->user('admin')?->hasPermission('calls.view') ?? false);
        if ($sort === 'rating' && ! $showRatings) {
            [$sort, $direction] = ['order_number', 'asc'];
        }
        $usersQuery = clone $query;
        if ($showRatings) {
            // Star ratings only: a skipped prompt is not a rating and never counts toward the average.
            $rated = static fn () => CallRating::query()->whereColumn('call_ratings.rated_user_id', 'users.id')
                ->where('call_ratings.skipped', false)->whereNotNull('call_ratings.stars');
            $usersQuery->addSelect([
                'rating_average' => $rated()->selectRaw('AVG(call_ratings.stars)'),
                'rating_count' => $rated()->selectRaw('COUNT(*)'),
            ]);
        }
        $sortColumns['rating'] = 'rating_average';
        // `order_number` is the display order members see on the website; it is the view where rows can be moved.
        // Ties (same join second) follow the id in the same direction, so newest first stays newest first.
        $usersQuery->orderBy($sortColumns[$sort], $direction);
        if ($sort === 'rating') {
            $usersQuery->orderBy('rating_count', $direction);
        }
        $usersQuery->orderBy('users.id', $sort === 'created_at' ? $direction : 'asc');
        $users = $usersQuery
            ->paginate((int) ($filters['per_page'] ?? 10))
            ->withQueryString()
            ->through(static fn (User $user): array => [
                'id' => $user->id,
                'rating' => $showRatings ? [
                    'average' => $user->rating_average === null ? null : round((float) $user->rating_average, 2),
                    'count' => (int) $user->rating_count,
                ] : null,
                'name' => $user->name ?: 'Unnamed user',
                'accountType' => $user->profile?->account_type,
                'profileImageUrl' => $canViewProfileImages && $user->profile_image_path !== null
                    ? route('admin.users.profile-image', $user)
                    : null,
                'status' => $user->status,
                'presenceStatus' => $user->profile?->account_type === 'boy' ? 'online' : $user->presence_status,
                'isVerified' => $user->is_verified,
                'orderNumber' => (int) $user->order_number,
                // Read from the profile loaded with the page (no extra query per row); the host's own "you are offline" push switch.
                'offlineAlertsEnabled' => (bool) ($user->profile?->offline_alerts_enabled ?? true),
            ]);

        $isUnfilteredManualOrder = $canReorderUsers
            && $sort === 'order_number'
            && $direction === 'asc'
            && ! ($filters['search'] ?? null)
            && ! ($filters['status'] ?? null)
            && ! ($filters['account_type'] ?? null)
            && ! ($filters['presence'] ?? null)
            && ! ($filters['from'] ?? null)
            && ! ($filters['to'] ?? null);
        $ordering = ['previousUserId' => null, 'nextUserId' => null];
        if ($isUnfilteredManualOrder && $users->firstItem() !== null) {
            $orderedUsers = self::applyScope(User::query(), $mode)->orderBy('order_number')->orderBy('id');
            if ($users->firstItem() > 1) {
                $previousUserId = (clone $orderedUsers)->offset($users->firstItem() - 2)->value('id');
                $ordering['previousUserId'] = $previousUserId === null ? null : (int) $previousUserId;
            }
            if ($users->lastItem() < $users->total()) {
                $nextUserId = (clone $orderedUsers)->offset($users->lastItem())->value('id');
                $ordering['nextUserId'] = $nextUserId === null ? null : (int) $nextUserId;
            }
        }

        // Heavy and only needed on a full load: a closure lets Inertia partial reloads (`only`) skip all of it.
        $analytics = function () use ($query, $mode, $filters, $from, $to): array {
            $summaryQuery = clone $query;
            $summaryQuery->reorder();
            $summary = [
                'matchingUsers' => (clone $summaryQuery)->count('users.id'),
                // The Hosts list counts girl accounts only; an account with no profile record has no type, so it is not a host.
                'newUsers' => self::applyScope(User::query(), $mode)->whereBetween('created_at', [$from, $to])->count(),
                'suspendedUsers' => (clone $summaryQuery)->where('users.status', 'suspended')->count('users.id'),
                'deletedUsers' => (clone $summaryQuery)->where('users.status', User::STATUS_DELETED)->count('users.id'),
                'profilesMissing' => $mode === 'hosts' ? 0 : self::applyScope(User::query(), $mode)->whereDoesntHave('profile')->count(),
            ];

            $registrationCounts = self::applyScope(User::query(), $mode)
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

            return [
                'summary' => $summary,
                'trend' => $trend,
                'accountTypes' => $segments,
                'profileCoverage' => $profileCoverage,
                'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            ];
        };

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'ordering' => $ordering,
            'filters' => $filters,
            'sorting' => ['sort' => $sort, 'direction' => $direction],
            'mode' => $mode,
            'analytics' => $analytics,
            'can' => [
                'suspend' => $request->user('admin')?->hasPermission('users.suspend') ?? false,
                'managePresence' => $request->user('admin')?->hasPermission('users.update') ?? false,
                'notifyBoys' => $mode === 'hosts' && ($request->user('admin')?->hasPermission('notifications.templates.manage') ?? false),
                'remindOffline' => $mode === 'hosts' && ($request->user('admin')?->hasPermission('users.update') ?? false),
                'manageVerification' => $request->user('admin')?->hasPermission('users.update') ?? false,
                'reorderUsers' => $canReorderUsers,
                'viewRatings' => $showRatings,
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
        $scope = $request->scope();
        if ($scope === 'users' && ($filters['account_type'] ?? null) === 'girl') {
            unset($filters['account_type']);
        }
        $users = $this->userQuery($filters, $from, $to, $scope)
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
            ['row_count' => $users->count(), 'scope' => $scope],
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

    /** The page scope: 'hosts' = girls only; 'users' = everyone who is not a girl (boys and accounts with no type yet). */
    private static function applyScope(Builder $builder, string $scope): Builder
    {
        return $scope === 'hosts'
            ? $builder->whereHas('profile', fn ($profile) => $profile->where('account_type', 'girl'))
            : $builder->whereDoesntHave('profile', fn ($profile) => $profile->where('account_type', 'girl'));
    }

    private function userQuery(array $filters, Carbon $from, Carbon $to, string $scope = 'users'): Builder
    {
        return self::applyScope(User::query(), $scope)
            ->select(['users.id', 'users.name', 'users.profile_image_path', 'users.status', 'users.presence_status', 'users.created_at', 'users.is_verified', 'users.order_number'])
            ->with('profile:id,user_id,account_type,offline_alerts_enabled')
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $pattern = '%'.$term.'%';
                // Email is contact data: searched only for admins who may see it (otherwise this would be an email oracle).
                $canSearchEmail = request()->user('admin')?->hasPermission('users.contact.view') === true;
                $builder->where(static fn ($nested) => $canSearchEmail
                    ? $nested->where('users.name', 'like', $pattern)->orWhere('users.email', 'like', $pattern)
                    : $nested->where('users.name', 'like', $pattern));
            })
            ->when($filters['status'] ?? null, fn ($builder, string $status) => $builder->where('users.status', $status))
            ->when($filters['account_type'] ?? null, fn ($builder, string $type) => $builder->whereHas('profile', fn ($profile) => $profile->where('account_type', $type)))
            ->when($filters['presence'] ?? null, fn ($builder, string $presence) => $presence === 'online' ? $builder->where('users.presence_status', 'online') : $builder->where(fn ($query) => $query->whereNull('users.presence_status')->orWhere('users.presence_status', '!=', 'online')))
            ->when($filters['from'] ?? null, fn ($builder) => $builder->where('users.created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($builder) => $builder->where('users.created_at', '<=', $to));
    }

    /**
     * The first page (10) of the star ratings a host received, newest first; the page loads the rest with "Load more"
     * through the listings endpoint. Skipped prompts are not ratings and are left out. Ratings sit with the calls
     * data, so they need calls.view, the same rule as the summary in the calls section.
     */
    private function hostRatingList(User $user, ?AdminUser $admin): ?LengthAwarePaginator
    {
        if ($user->profile?->account_type !== 'girl' || ! ($admin?->hasPermission('calls.view') ?? false)) {
            return null;
        }

        return $this->hostRatingQuery($user)
            ->paginate(10, ['id', 'call_session_id', 'rater_user_id', 'stars', 'comment', 'created_at'], 'ratings_page', 1)
            ->through(fn (CallRating $rating): array => $this->ratingItem($rating));
    }

    private function hostRatingQuery(User $user): Builder
    {
        return CallRating::query()
            ->where('rated_user_id', $user->getKey())
            ->where('skipped', false)
            ->whereNotNull('stars')
            ->with(['rater:id,name', 'rater.profile:id,user_id,account_type'])
            ->orderByDesc('id');
    }

    /** @return array<string, mixed> */
    private function ratingItem(CallRating $rating): array
    {
        return [
            'id' => (int) $rating->id,
            'callId' => (int) $rating->call_session_id,
            'stars' => (int) $rating->stars,
            'comment' => $rating->comment,
            'rater' => $rating->rater === null ? null : [
                'id' => (int) $rating->rater->id,
                'name' => $rating->rater->name ?: 'Unnamed user',
                'accountType' => $rating->rater->profile?->account_type,
            ],
            'createdAt' => $rating->created_at?->toISOString(),
        ];
    }

    /**
     * "Load more" for the member page: the next rows of one listing after `offset`, in the shape of the initial
     * props. Each list needs the permission of its section (and the member's gender where the data is gender-only);
     * a list that does not exist for this member is a 404.
     */
    public function listing(Request $request, User $user, string $list, AdminUserDetailsService $details): JsonResponse
    {
        $admin = Auth::guard('admin')->user();
        $rules = [
            'status-history' => [null, null],
            'presence-history' => [null, null],
            'plan-history' => [null, 'girl'],
            'wallet' => ['wallets.view', null],
            'payments' => ['payments.view', 'boy'],
            'withdrawals' => ['withdrawals.review', 'girl'],
            'calls' => ['calls.view', null],
            'ratings' => ['calls.view', 'girl'],
            'stories' => ['stories.view', null],
            'reports' => ['reports.review', null],
            'spotlight' => ['spotlight.view', 'boy'],
        ];
        abort_unless(isset($rules[$list]), 404);
        [$permission, $gender] = $rules[$list];
        abort_if($permission !== null && ! ($admin?->hasPermission($permission) ?? false), 403);
        $user->loadMissing('profile:id,user_id,account_type');
        abort_if($gender !== null && $user->profile?->account_type !== $gender, 404);

        $validator = validator($request->query(), ['offset' => ['nullable', 'integer', 'min:0', 'max:100000']]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Invalid offset.', 'errors' => $validator->errors()], 422);
        }
        $offset = (int) ($validator->validated()['offset'] ?? 0);
        $limit = AdminUserDetailsService::LOAD_MORE;

        if ($list === 'ratings') {
            $rows = $this->hostRatingQuery($user)
                ->offset($offset)->limit($limit + 1)
                ->get(['id', 'call_session_id', 'rater_user_id', 'stars', 'comment', 'created_at']);

            return response()->json([
                'data' => $rows->take($limit)->map(fn (CallRating $rating): array => $this->ratingItem($rating))->values()->all(),
                'hasMore' => $rows->count() > $limit,
            ]);
        }

        return response()->json($details->page((int) $user->getKey(), $list, $offset, $limit));
    }

    private static function csvSafeText(string $value): string
    {
        return preg_match('/^[\x00-\x20]*[=+\-@]/u', $value) === 1 ? "'".$value : $value;
    }

    public function show(AdminUserIndexRequest $request, User $user, AdminUserDetailsService $details): Response
    {
        $admin = Auth::guard('admin')->user();
        $user->load(['profile:id,user_id,account_type,date_of_birth,date_of_birth_confirmed_at,date_of_birth_confirmed_by,date_of_birth_confirmation_source,city,occupation,bio,interests,notifications_enabled', 'hostCallPlan']);
        $statusHistory = $details->statusHistory((int) $user->getKey());
        // A deleted account is read-only: no management action is offered.
        $live = ! $user->isDeleted();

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
                'statusHistory' => $statusHistory['data'],
                'statusHistoryHasMore' => $statusHistory['hasMore'],
            ],
            // Closures: Inertia partial reloads (`only`) skip these heavy props.
            'details' => fn () => $details->details($user, $admin),
            'ratingList' => fn () => $this->hostRatingList($user, $admin),
            'filters' => $request->filters(),
            'can' => [
                'suspend' => $live && $admin?->hasPermission('users.suspend') ?? false,
                'managePresence' => $live && $admin?->hasPermission('users.update') ?? false,
                'manageVerification' => $live && $admin?->hasPermission('users.update') ?? false,
                'manageNotifications' => $live && $admin?->hasPermission('users.update') ?? false,
                'manageExploreVisibility' => $live && $admin?->hasPermission('users.update') ?? false,
                'manageEarningsHold' => $live && $admin?->hasPermission('withdrawals.approve') ?? false,
                'confirmDateOfBirth' => $live && ($admin?->hasPermission('users.update') ?? false)
                    && ($admin?->hasPermission('users.profile.view') ?? false),
                'manageCoinSpending' => $live && $admin?->hasPermission('wallets.adjust') ?? false,
                'reviewProfileImages' => $live && $admin?->hasPermission('users.profile.moderate') ?? false,
                'edit' => $live && ($admin?->hasPermission('users.update') ?? false)
                    && ($admin?->hasPermission('users.profile.view') ?? false),
            ],
        ]);
    }

    public function edit(AdminUserIndexRequest $request, User $user): Response
    {
        $this->refuseDeleted($user);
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

    public function update(UpdateUserRequest $request, User $user, UserProfileUpdateService $service): \Symfony\Component\HttpFoundation\Response
    {
        $this->refuseDeleted($user);
        $validated = $request->validated();
        $expected = is_array($validated['expected'] ?? null) ? $validated['expected'] : [];
        // The phone number is the member's login: moving it needs a fresh MFA check (the same step-up as wallet adjustments).
        // The route-bound member is read before the service's lock, so it cannot prove the phone is unchanged. The step-up is
        // skipped only when the form says the phone was loaded as exactly the submitted value; the service's locked stale
        // check then rejects the save if it changed underneath.
        $phoneMoves = false;
        if (array_key_exists('phone_number', $validated)) {
            $phoneMoves = ! (array_key_exists('phone_number', $expected)
                && trim((string) $expected['phone_number']) === trim((string) $validated['phone_number']));
        }
        // Moving the member to another call plan, or flipping the paid-host switch, is the pricing change that
        // PATCH users/{user}/host-plan already guards with step-up, so it needs the same check here.
        $planMoves = (array_key_exists('host_call_plan_id', $validated)
                && ($validated['host_call_plan_id'] === null ? null : (int) $validated['host_call_plan_id']) !== ($user->host_call_plan_id === null ? null : (int) $user->host_call_plan_id))
            || (array_key_exists('is_paid_host', $validated) && (bool) $validated['is_paid_host'] !== (bool) $user->is_paid_host);
        // The route-bound member was read before the service's lock, so a field submitted without an `expected` entry that
        // matches it cannot prove it is unchanged (another admin may have moved it meanwhile): it needs the step-up too.
        // The Edit page sends `expected` for the fields it changed only, so a no-change save still needs no MFA.
        if (array_key_exists('host_call_plan_id', $validated)
            && ! (array_key_exists('host_call_plan_id', $expected) && (string) $expected['host_call_plan_id'] === (string) $validated['host_call_plan_id'])) {
            $planMoves = true;
        }
        if (array_key_exists('is_paid_host', $validated)
            && ! (array_key_exists('is_paid_host', $expected) && filter_var($expected['is_paid_host'], FILTER_VALIDATE_BOOLEAN) === (bool) $validated['is_paid_host'])) {
            $planMoves = true;
        }
        if ($phoneMoves || $planMoves) {
            $passed = new \Symfony\Component\HttpFoundation\Response('', 204);
            $stepUp = app(RequireRecentAdminMfa::class)->handle($request, static fn () => $passed);
            if ($stepUp !== $passed) {
                return $stepUp;
            }
        }
        $orderService = app(UserDisplayOrderService::class);
        $filters = array_intersect_key($request->query(), array_flip(['search', 'status', 'account_type', 'from', 'to', 'sort', 'direction', 'per_page']));
        $url = route('admin.users.show', $user->getKey());
        if ($filters !== []) {
            $url .= '?'.http_build_query($filters);
        }
        $staleRedirect = fn () => redirect()
            ->to(route('admin.users.edit', $user->getKey()).($filters !== [] ? '?'.http_build_query($filters) : ''))
            ->with('error', 'This member was changed by someone else while you were editing. The latest details are loaded; review and save again.');

        // A listing position moved by someone else since the form loaded is stale too: compare with a fresh order_number before anything is written.
        if (array_key_exists('display_position', $expected)) {
            $freshPosition = (string) (int) User::query()->whereKey($user->getKey())->value('order_number');
            if (trim((string) $expected['display_position']) !== $freshPosition) {
                return $staleRedirect();
            }
        }
        $movesPosition = isset($validated['display_position']) && (int) $validated['display_position'] !== (int) $user->order_number;
        try {
            $service->update(
                $request,
                $request->user('admin'),
                $user,
                array_intersect_key($validated, array_flip(['name', 'phone_number', 'host_call_plan_id', 'video_call_enabled', 'audio_call_enabled', 'chat_enabled', 'is_paid_host', 'account_type', 'date_of_birth', 'city', 'occupation', 'bio'])),
                $validated['reason'],
                $request->file('profile_image'),
                allowUnchanged: $movesPosition,
                expected: $expected,
            );
        } catch (StaleMemberEditException) {
            return $staleRedirect();
        }
        if ($movesPosition) {
            try {
                $orderService->setPosition(
                    $request,
                    $request->user('admin'),
                    $user,
                    (int) $validated['display_position'],
                    $validated['reason'],
                    array_key_exists('display_position', $expected) ? (int) trim((string) $expected['display_position']) : null,
                );
            } catch (StaleMemberEditException) {
                // The other changes (if any) were already saved in their own transaction; say so, so the admin does not
                // think nothing was recorded.
                $savedOther = array_intersect_key($validated, array_flip(['name', 'phone_number', 'host_call_plan_id', 'video_call_enabled', 'audio_call_enabled', 'chat_enabled', 'is_paid_host', 'account_type', 'date_of_birth', 'city', 'occupation', 'bio'])) !== []
                    || $request->hasFile('profile_image');

                return $savedOther
                    ? redirect()
                        ->to(route('admin.users.edit', $user->getKey()).($filters !== [] ? '?'.http_build_query($filters) : ''))
                        ->with('error', 'The other changes were saved, but the listing position was changed by someone else meanwhile. The latest position is loaded; review it and save again.')
                    : $staleRedirect();
            }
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
        abort_unless(in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true), 404);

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
        $this->refuseDeleted($user);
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
        $this->refuseDeleted($user);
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

            if (! $next) {
                // Verification removed: sign the member out everywhere, after this change is committed.
                app(MemberSessionTerminator::class)->terminateAfterCommit($locked, MemberSessionEnded::CODE_VERIFICATION_REMOVED);
            }

            return $locked;
        });

        if ($changed !== null) {
            // Boys and girls, on every change. When verification was removed the member was just signed out and her push devices
            // are gone, so the dispatcher records the push as skipped (no_device); the inbox row is still stored.
            app(AutomaticNotificationDispatcher::class)->send(
                AutomaticNotificationKeys::ACCOUNT_VERIFICATION,
                $changed,
                ['status' => $next ? 'verified' : 'not verified'],
                ['path' => '/home', 'link' => '/home'],
                null,
                null,
                false,
                $next ? 'account.verified' : 'account.unverified',
                $next
                    ? ['title' => 'notifications.profile_verified.title', 'message' => 'notifications.profile_verified.message']
                    : ['title' => 'notifications.profile_unverified.title', 'message' => 'notifications.profile_unverified.message'],
            );
        }

        if ($changed !== null && mb_strtolower(trim((string) $changed->profile?->account_type)) === 'girl') {
            if (! $next) {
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
        $this->refuseDeleted($user);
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
        $this->refuseDeleted($user);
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

    /** Confirms the date of birth saved for a member (an admin edit leaves it unconfirmed). */
    public function confirmDateOfBirth(ConfirmUserDateOfBirthRequest $request, User $user, UserProfileUpdateService $service): RedirectResponse
    {
        $this->refuseDeleted($user);
        $validated = $request->validated();
        $service->confirmDateOfBirth($request, $request->user('admin'), $user, $validated['date_of_birth'], $validated['reason']);

        return back()->with('success', 'Date of birth confirmed and recorded.');
    }

    /** Hold or release a host's earnings (withdrawals pause while held); placed automatically after refunds/chargebacks. */
    public function updateEarningsHold(UpdateUserEarningsHoldRequest $request, User $user, AdminAuditService $audit): RedirectResponse
    {
        $this->refuseDeleted($user);
        $validated = $request->validated();
        $hold = (bool) $validated['earnings_held'];

        DB::transaction(function () use ($request, $user, $audit, $hold, $validated): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $before = ['earnings_held_at' => $locked->earnings_held_at?->toISOString(), 'earnings_hold_reason' => $locked->earnings_hold_reason];
            if (($locked->earnings_held_at !== null) === $hold) {
                return;
            }
            // A release is recorded with the chargebacks still open on the people who paid this host (what the administrator saw).
            $openDisputes = $hold ? [] : app(WithdrawalRiskPresenter::class)->openPayerDisputes((int) $locked->getKey());
            $locked->forceFill($hold
                ? ['earnings_held_at' => now(), 'earnings_hold_reason' => mb_substr((string) $validated['reason'], 0, 255)]
                : ['earnings_held_at' => null, 'earnings_hold_reason' => null])->save();
            $audit->record($request, $hold ? 'users.earnings_held' : 'users.earnings_hold_released', 'succeeded', $request->user('admin'), User::class, $locked->getKey(), $validated['reason'], $before, ['earnings_held_at' => $locked->earnings_held_at?->toISOString(), 'earnings_hold_reason' => $locked->earnings_hold_reason] + ($hold ? [] : ['open_payer_disputes' => $openDisputes]));
            event(new MemberPageUpdated((int) $locked->getKey(), ['earnings']));
        });

        return back()->with('success', $hold ? 'Earnings put on hold and recorded.' : 'Earnings hold released and recorded.');
    }

    /** Lists or hides a member in Explore, Home's Active list and random calls; open lists update live. */
    public function updateExploreVisibility(UpdateUserExploreVisibilityRequest $request, User $user, AdminAuditService $audit): RedirectResponse
    {
        $this->refuseDeleted($user);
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
        $scope = $request->scope();

        // Both members must belong to the page's scope: Users moves boys (and untyped) among themselves, Hosts girls among girls.
        $inScope = self::applyScope(User::query(), $scope)->whereIn('users.id', [$userId, $targetId])->count();
        if ($inScope !== 2) {
            throw ValidationException::withMessages(['target_id' => $scope === 'hosts' ? 'Hosts can only be moved among hosts.' : 'Users can only be moved among users.']);
        }

        $reordered = DB::transaction(function () use ($request, $audit, $userId, $targetId, $placement, $scope): bool {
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

            // The query builder bypasses the User observer. The event carries every id whose stored order_number changed
            // (renumbering to 1..N can change rows that did not move in the list), or none (refresh all) when many changed.
            $storedOrder = $users->mapWithKeys(static fn (User $user): array => [(int) $user->id => $user->order_number === null ? null : (int) $user->order_number])->all();
            $changedIds = [];
            foreach ($orderedIds as $index => $id) {
                if ($storedOrder[$id] !== $index + 1) {
                    $changedIds[] = $id;
                }
            }
            AdminUsersUpdated::dispatch($changedIds, ['order_number']);

            $audit->record(
                $request,
                'users.reordered',
                'succeeded',
                $request->user('admin'),
                User::class,
                $userId,
                $scope === 'hosts' ? 'Reordered the admin hosts list.' : 'Reordered the admin users list.',
                ['position' => $previousOrder],
                ['position' => $newOrder, 'target_user_id' => $targetId, 'placement' => $placement, 'scope' => $scope],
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
