<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminUserIndexRequest;
use App\Http\Requests\Admin\ExportUsersRequest;
use App\Http\Requests\Admin\UpdateUserPresenceRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Requests\Admin\UpdateUserStatusRequest;
use App\Models\User;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\UserPresenceService;
use App\Services\Admin\UserProfileUpdateService;
use App\Services\Admin\UserStatusService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class UserController extends Controller
{
    public function index(AdminUserIndexRequest $request): Response
    {
        $filters = $request->filters();
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();

        $query = $this->userQuery($filters, $from, $to);

        $sortColumns = ['created_at' => 'users.created_at', 'name' => 'users.name', 'status' => 'users.status'];
        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['direction'] ?? 'desc';
        $canViewProfileImages = $request->user('admin')?->hasPermission('users.profile.view') ?? false;

        $users = (clone $query)
            ->orderBy($sortColumns[$sort], $direction)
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
                'presenceStatus' => $user->presence_status,
                'createdAt' => $user->created_at?->toISOString(),
            ]);

        $summaryQuery = clone $query;
        $summaryQuery->reorder();
        $summary = [
            'matchingUsers' => (clone $summaryQuery)->count('users.id'),
            'newUsers' => User::query()->whereBetween('created_at', [$from, $to])->count(),
            'suspendedUsers' => (clone $summaryQuery)->where('users.status', 'suspended')->count('users.id'),
            'profilesMissing' => User::query()->whereDoesntHave('profile')->count(),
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
            'filters' => $filters,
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
        $sortColumns = ['created_at' => 'users.created_at', 'name' => 'users.name', 'status' => 'users.status'];
        $users = $this->userQuery($filters, $from, $to)
            ->orderBy($sortColumns[$filters['sort'] ?? 'created_at'], $filters['direction'] ?? 'desc')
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
            ->select(['users.id', 'users.name', 'users.profile_image_path', 'users.status', 'users.presence_status', 'users.created_at'])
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
            ->when($filters['from'] ?? null, fn ($builder) => $builder->where('users.created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($builder) => $builder->where('users.created_at', '<=', $to));
    }

    private static function csvSafeText(string $value): string
    {
        return preg_match('/^[\x00-\x20]*[=+\-@]/u', $value) === 1 ? "'".$value : $value;
    }

    public function show(AdminUserIndexRequest $request, User $user): Response
    {
        $admin = Auth::guard('admin')->user();
        $user->load('profile:id,user_id,account_type,city,occupation');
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
            'filters' => $request->filters(),
            'can' => [
                'suspend' => $admin?->hasPermission('users.suspend') ?? false,
                'edit' => ($admin?->hasPermission('users.update') ?? false)
                    && ($admin?->hasPermission('users.profile.view') ?? false),
            ],
        ]);
    }

    public function edit(AdminUserIndexRequest $request, User $user): Response
    {
        $user->load('profile:id,user_id,account_type,date_of_birth,city,occupation,bio');

        return Inertia::render('Admin/Users/Edit', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'profileImageUrl' => $user->profile_image_path !== null
                    ? route('admin.users.profile-image', $user)
                    : null,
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
        $service->update(
            $request,
            $request->user('admin'),
            $user,
            array_merge(
                ['name' => $validated['name']],
                array_intersect_key($validated, array_flip(['account_type', 'date_of_birth', 'city', 'occupation', 'bio'])),
            ),
            $validated['reason'],
            $request->file('profile_image'),
        );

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
}
