<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Events\MemberPageUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminSpotlightIndexRequest;
use App\Http\Requests\Admin\UpdateSpotlightSettingsRequest;
use App\Models\SpotlightBooking;
use App\Models\SpotlightSetting;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\PhoneMask;
use App\Services\Spotlight\SpotlightAudienceNotifier;
use App\Services\Spotlight\SpotlightBookingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

final class SpotlightController extends Controller
{
    public function index(AdminSpotlightIndexRequest $request): Response
    {
        $filters = $request->validated();
        $canViewAnalytics = $request->user('admin')->hasPermission('spotlight.analytics.view');
        $tab = $filters['tab'] ?? ($canViewAnalytics ? 'dashboard' : 'bookings');
        abort_unless($tab !== 'dashboard' || $canViewAnalytics, 403);
        $settings = SpotlightSetting::query()->findOrFail(1);
        $timezone = $settings->timezone ?: 'UTC';
        $from = $filters['from'] ?? now($timezone)->subDays(29)->toDateString();
        $to = $filters['to'] ?? now($timezone)->addDays(30)->toDateString();
        $today = now($timezone)->toDateString();
        abort_if($from > $to || Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 366, 422);

        $bookingQuery = SpotlightBooking::query()->with(['dates', 'user:id,name,status'])->when($filters['status'] ?? null, function (Builder $query, string $status) use ($today): void {
            match ($status) {
                'active' => $query->where('status', 'confirmed')->whereHas('dates', fn (Builder $dates) => $dates->whereDate('spotlight_date', $today)),
                'upcoming' => $query->where('status', 'confirmed')->whereHas('dates', fn (Builder $dates) => $dates->whereDate('spotlight_date', '>', $today)),
                'completed' => $query->where('status', 'confirmed')->whereDoesntHave('dates', fn (Builder $dates) => $dates->whereDate('spotlight_date', '>=', $today)),
                default => $query->where('status', $status),
            };
        })
            ->when($filters['gender'] ?? null, fn (Builder $query, string $gender) => $query->where('gender_category', $gender))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('created_at', '<=', $date))
            ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $query->where(fn (Builder $inner) => $inner->where('reference', 'like', '%'.$term.'%')->orWhere('user_name_snapshot', 'like', '%'.$term.'%'));
            });
        $sorts = ['reference' => 'reference', 'user_name_snapshot' => 'user_name_snapshot', 'gender_category' => 'gender_category', 'day_count' => 'day_count', 'coins_charged' => 'coins_charged', 'status' => 'status', 'created_at' => 'created_at'];
        $sort = $filters['sort'] ?? 'created_at';
        $bookings = (clone $bookingQuery)->orderBy($sorts[$sort], $filters['direction'] ?? 'desc')->orderBy('id')->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();
        $metrics = [
            'totalBookings' => SpotlightBooking::query()->count(),
            'active' => SpotlightBooking::query()->where('status', 'confirmed')->whereHas('dates', fn (Builder $query) => $query->whereDate('spotlight_date', now($timezone)->toDateString()))->count(),
            'upcoming' => SpotlightBooking::query()->where('status', 'confirmed')->whereHas('dates', fn (Builder $query) => $query->whereDate('spotlight_date', '>', now($timezone)->toDateString()))->count(),
            'completed' => SpotlightBooking::query()->where('status', 'confirmed')->whereDoesntHave('dates', fn (Builder $query) => $query->whereDate('spotlight_date', '>=', now($timezone)->toDateString()))->count(),
            'cancelled' => SpotlightBooking::query()->where('status', 'cancelled')->count(),
            'coinsCharged' => (int) DB::table('wallet_ledger_entries')->where('reference_type', 'spotlight_booking')->where('direction', 'debit')->sum('units'),
            'coinsRefunded' => (int) DB::table('wallet_ledger_entries')->where('reference_type', 'spotlight_refund')->where('direction', 'credit')->sum('units'),
            'boys' => SpotlightBooking::query()->where('gender_category', 'boy')->count(),
            'girls' => SpotlightBooking::query()->where('gender_category', 'girl')->count(),
        ];
        $metrics['netCoins'] = $metrics['coinsCharged'] - $metrics['coinsRefunded'];
        $daysInRange = Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;
        $occupiedSlots = DB::table('spotlight_slots')->whereBetween('spotlight_date', [$from, $to])->where('status', 'reserved')->count();
        $metrics['occupancyRate'] = $daysInRange > 0 ? round(($occupiedSlots / ($daysInRange * 2)) * 100, 1) : 0;
        $trendRows = SpotlightBooking::query()->selectRaw('DATE(created_at) as day, COUNT(*) as total')->whereBetween('created_at', [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()])->groupBy('day')->pluck('total', 'day');
        $trend = [];
        for ($day = Carbon::parse($from); $day->lte(Carbon::parse($to)); $day->addDay()) {
            $trend[] = ['date' => $day->toDateString(), 'bookings' => (int) ($trendRows[$day->toDateString()] ?? 0)];
        }
        $slots = DB::table('spotlight_slots')->whereBetween('spotlight_date', [$from, $to])->orderBy('spotlight_date')->get()->keyBy(fn ($slot): string => $slot->spotlight_date.'|'.$slot->gender_category);
        $calendar = [];
        for ($date = Carbon::parse($from); $date->lte(Carbon::parse($to)); $date->addDay()) {
            foreach (['boy', 'girl'] as $gender) {
                $key = $date->toDateString().'|'.$gender;
                $slot = $slots->get($key);
                $status = $slot?->status ?? 'available';
                if ($status === 'reserved') {
                    $status = $date->toDateString() < $today ? 'completed' : ($date->toDateString() === $today ? 'active' : 'reserved');
                }
                $calendar[] = ['date' => $date->toDateString(), 'gender' => $gender, 'status' => $status, 'bookingId' => $slot?->booking_id, 'reason' => $slot?->block_reason];
            }
        }
        $upcomingAvailableDates = [];
        for ($offset = 1; $offset <= 7; $offset++) {
            $date = now($timezone)->addDays($offset)->toDateString();
            foreach (['boy', 'girl'] as $gender) {
                $slot = $slots->get($date.'|'.$gender);
                if (($slot?->status ?? 'available') === 'available') {
                    $upcomingAvailableDates[] = ['date' => $date, 'gender' => $gender];
                }
            }
        }

        return Inertia::render('Admin/Spotlight/Index', [
            'tab' => $tab, 'settings' => $settings, 'metrics' => $canViewAnalytics ? $metrics : null, 'trend' => $canViewAnalytics ? $trend : [],
            'bookings' => $bookings->through(fn (SpotlightBooking $booking): array => $this->bookingRow($booking, $timezone)),
            'slots' => $calendar,
            'upcomingAvailableDates' => $canViewAnalytics ? $upcomingAvailableDates : [],
            'filters' => ['from' => $from, 'to' => $to, 'search' => $filters['search'] ?? '', 'status' => $filters['status'] ?? '', 'gender' => $filters['gender'] ?? '', 'sort' => $sort, 'direction' => $filters['direction'] ?? 'desc'],
            'can' => ['viewAnalytics' => $canViewAnalytics, 'viewUsers' => $request->user('admin')->hasPermission('users.view'), 'manageSettings' => $request->user('admin')->hasPermission('spotlight.settings.manage'), 'manageCalendar' => $request->user('admin')->hasPermission('spotlight.calendar.manage'), 'cancel' => $request->user('admin')->hasPermission('spotlight.cancel'), 'refund' => $request->user('admin')->hasPermission('spotlight.refund')],
        ]);
    }

    public function show(Request $request, SpotlightBooking $booking): Response
    {
        $booking->load(['dates', 'user.profile']);
        $debit = DB::table('wallet_ledger_entries')->where('idempotency_key', $booking->debit_ledger_key)->first();
        $refund = $booking->refund_ledger_key ? DB::table('wallet_ledger_entries')->where('idempotency_key', $booking->refund_ledger_key)->first() : null;
        $history = DB::table('spotlight_admin_events')->where('booking_id', $booking->getKey())->orderBy('created_at')->get();

        return Inertia::render('Admin/Spotlight/Show', [
            'booking' => $this->bookingRow($booking, SpotlightSetting::query()->value('timezone') ?: 'UTC'),
            'profile' => $booking->user ? ['id' => $booking->user->getKey(), 'name' => $booking->user_name_snapshot, 'status' => $booking->user->status, 'gender' => $booking->user->profile?->account_type] : null,
            'pricingSnapshot' => $booking->pricing_snapshot,
            'ledger' => collect([$debit, $refund])->filter()->map(fn ($row): array => ['direction' => $row->direction, 'units' => (int) $row->units, 'balanceAfter' => (int) $row->balance_after, 'referenceType' => $row->reference_type, 'createdAt' => $row->created_at])->values(),
            'history' => $history->map(fn ($row): array => ['event' => $row->event_type, 'reason' => $row->reason, 'details' => json_decode($row->details ?? '[]', true), 'createdAt' => $row->created_at]),
            'can' => ['viewUsers' => $request->user('admin')->hasPermission('users.view'), 'cancel' => $request->user('admin')->hasPermission('spotlight.cancel'), 'refund' => $request->user('admin')->hasPermission('spotlight.refund')],
        ]);
    }

    public function updateSettings(UpdateSpotlightSettingsRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->safe()->except('reason');
        DB::transaction(function () use ($request, $audit, $data): void {
            $settings = SpotlightSetting::query()->lockForUpdate()->findOrFail(1);
            $before = $settings->only(['enabled', 'visible', 'pricing', 'minimum_days', 'maximum_days', 'advance_days', 'timezone', 'cancellation_policy']);
            $settings->fill($data)->save();
            $audit->record($request, 'spotlight.settings_updated', 'succeeded', $request->user('admin'), SpotlightSetting::class, 1, $request->string('reason')->trim()->toString(), $before, $settings->fresh()->only(array_keys($before)));
        });
        // Visibility, window or timezone may change what both homes show.
        app(SpotlightAudienceNotifier::class)->announceBoth(['spotlight']);

        return back()->with('success', 'Spotlight settings updated. Existing confirmed bookings remain unchanged.');
    }

    public function block(Request $request, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'gender' => ['required', 'in:boy,girl'], 'reason' => ['required', 'string', 'max:255']]);
        if ($data['date'] <= now(SpotlightSetting::query()->findOrFail(1)->timezone ?: 'UTC')->toDateString()) {
            throw ValidationException::withMessages(['date' => 'Only future calendar dates can be blocked.']);
        }
        DB::transaction(function () use ($request, $audit, $data): void {
            DB::table('spotlight_slots')->insertOrIgnore(['spotlight_date' => $data['date'], 'gender_category' => $data['gender'], 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
            $slot = DB::table('spotlight_slots')->where('spotlight_date', $data['date'])->where('gender_category', $data['gender'])->lockForUpdate()->first();
            if ($slot->status !== 'available') {
                throw ValidationException::withMessages(['date' => 'Only available dates can be blocked.']);
            }
            DB::table('spotlight_slots')->where('id', $slot->id)->update(['status' => 'blocked', 'blocked_by_admin_id' => $request->user('admin')->getKey(), 'block_reason' => $data['reason'], 'updated_at' => now()]);
            DB::table('spotlight_admin_events')->insert(['admin_user_id' => $request->user('admin')->getKey(), 'event_type' => 'date_blocked', 'reason' => $data['reason'], 'details' => json_encode(['date' => $data['date'], 'gender' => $data['gender']]), 'created_at' => now()]);
            $audit->record($request, 'spotlight.date_blocked', 'succeeded', $request->user('admin'), null, null, $data['reason'], null, ['date' => $data['date'], 'gender' => $data['gender']]);
        });

        return back()->with('success', 'Spotlight date blocked.');
    }

    public function unblock(Request $request, string $date, string $gender, AdminAuditService $audit): RedirectResponse
    {
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && in_array($gender, ['boy', 'girl'], true), 404);
        DB::transaction(function () use ($request, $date, $gender, $audit): void {
            $slot = DB::table('spotlight_slots')->where('spotlight_date', $date)->where('gender_category', $gender)->lockForUpdate()->first();
            abort_unless($slot && $slot->status === 'blocked', 409);
            DB::table('spotlight_slots')->where('id', $slot->id)->update(['status' => 'available', 'blocked_by_admin_id' => null, 'block_reason' => null, 'updated_at' => now()]);
            DB::table('spotlight_admin_events')->insert(['admin_user_id' => $request->user('admin')->getKey(), 'event_type' => 'date_unblocked', 'reason' => 'Admin released date block', 'details' => json_encode(['date' => $date, 'gender' => $gender]), 'created_at' => now()]);
            $audit->record($request, 'spotlight.date_unblocked', 'succeeded', $request->user('admin'), null, null, 'Admin released date block', ['date' => $date, 'gender' => $gender], null);
        });

        return back()->with('success', 'Spotlight date is available again.');
    }

    public function cancel(Request $request, SpotlightBooking $booking, SpotlightBookingService $service, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $complimentary = $booking->payment_status === SpotlightBookingService::COMPLIMENTARY || $booking->coins_charged === 0;
        DB::transaction(function () use ($request, $booking, $service, $audit, $data, $complimentary): void {
            $cancelled = $service->cancel($booking, $request->user('admin'), $data['reason']);
            $audit->record($request, $complimentary ? 'spotlight.complimentary_booking_cancelled' : 'spotlight.booking_cancelled_refunded', 'succeeded', $request->user('admin'), SpotlightBooking::class, $cancelled->getKey(), $data['reason'], ['status' => $booking->status, 'coins' => $booking->coins_charged], ['status' => $cancelled->status, 'payment_status' => $cancelled->payment_status, 'coins_refunded' => $complimentary ? 0 : $cancelled->coins_charged]);
        });
        // The booked member's own page (coins may be back) and the opposite role's Featured section both change.
        $notifier = app(SpotlightAudienceNotifier::class);
        if ($booking->user_id !== null) {
            $notifier->announceOwner((int) $booking->user_id, ['spotlight', 'home', 'wallet']);
        }
        $notifier->announce((string) $booking->gender_category, ['spotlight']);

        return back()->with('success', $complimentary ? 'Featured booking cancelled.' : 'Booking cancelled and coins refunded.');
    }

    /** Girls cannot buy Spotlight: the team picks them. The booking is complimentary (0 coins, no wallet or ledger entry). */
    public function featureGirl(Request $request, SpotlightBookingService $service, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'dates' => ['required', 'array', 'min:1', 'max:30'],
            'dates.*' => ['required', 'date_format:Y-m-d', 'distinct'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $girl = User::query()->findOrFail($data['user_id']);
        $booking = DB::transaction(function () use ($request, $service, $audit, $girl, $data): SpotlightBooking {
            $booking = $service->featureGirl($girl, $data['dates'], $request->user('admin'));
            $dates = $booking->dates->pluck('spotlight_date')->map(fn ($date) => $date->toDateString())->all();
            DB::table('spotlight_admin_events')->insert([
                'admin_user_id' => $request->user('admin')->getKey(), 'booking_id' => $booking->getKey(), 'event_type' => 'featured_girl',
                'reason' => $data['reason'], 'details' => json_encode(['user_id' => $girl->getKey(), 'dates' => $dates]), 'created_at' => now(),
            ]);
            $audit->record($request, 'spotlight.girl_featured', 'succeeded', $request->user('admin'), SpotlightBooking::class, $booking->getKey(), $data['reason'], null,
                ['user_id' => $girl->getKey(), 'dates' => $dates, 'coins' => 0, 'payment_status' => $booking->payment_status]);

            return $booking;
        }, 3);
        try {
            event(new MemberPageUpdated((int) $girl->getKey(), ['spotlight', 'home']));
            event(new MemberPageUpdated(0, ['spotlight', 'home'], 'boy'));
        } catch (Throwable $exception) {
            report($exception);
        }
        $count = $booking->dates->count();

        return back()->with('success', $girl->name.' is featured on '.$count.($count === 1 ? ' date.' : ' dates.'));
    }

    /** Small search for the "Feature a girl" panel: up to 10 girls who would actually show in the members' Spotlight. */
    public function searchGirls(Request $request): JsonResponse
    {
        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? ''));
        if (mb_strlen($search) < 2) {
            return response()->json(['data' => []]);
        }
        $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
        $canViewImages = $request->user('admin')->hasPermission('users.profile.view');
        // Phone lookup needs users.contact.view and an exact full number, so a partial match can never rebuild a number digit by digit.
        $phone = $request->user('admin')->hasPermission('users.contact.view') ? $this->phoneCandidates($search) : null;
        $girls = User::query()->with('profile:id,user_id,city')
            ->where('status', 'active')->where('is_verified', true)
            ->where(fn (Builder $query) => $query->where('is_paid_host', false)->orWhereHas('hostCallPlan'))
            ->whereHas('profile', fn (Builder $profile) => UserProfile::whereAgeAllowed($profile->where('account_type', 'girl'))->whereNotNull('city')->whereRaw("TRIM(city) <> ''"))
            ->where(function (Builder $query) use ($term, $phone): void {
                $query->where('name', 'like', $term);
                if ($phone !== null) {
                    $query->orWhereIn('phone_number', $phone);
                }
            })
            ->orderBy('name')->orderBy('id')->limit(10)->get();

        return response()->json(['data' => $girls->map(fn (User $user): array => [
            'id' => $user->getKey(), 'name' => $user->name, 'phone' => PhoneMask::mask($user->phone_number), 'city' => $user->profile?->city,
            'photoUrl' => $canViewImages && $user->profile_image_path !== null ? route('admin.users.profile-image', $user) : null,
        ])->all()]);
    }

    /** @return list<string>|null Stored forms of one full phone number (digits, +, optional 91 prefix), or null when the term is not a full number. */
    private function phoneCandidates(string $search): ?array
    {
        $digits = preg_replace('/\D+/', '', $search) ?? '';
        if (preg_match('/^[\d\s+()-]+$/', $search) !== 1) {
            return null;
        }
        $national = strlen($digits) === 12 && str_starts_with($digits, '91') ? substr($digits, 2) : $digits;
        if (strlen($national) !== 10) {
            return null;
        }

        return ['+91'.$national, '91'.$national, $national];
    }

    private function bookingRow(SpotlightBooking $booking, string $timezone): array
    {
        $dates = $booking->dates->pluck('spotlight_date')->map(fn ($date) => $date->toDateString())->all();
        $today = now($timezone)->toDateString();
        $placementStatus = $booking->status === 'cancelled' ? 'cancelled'
            : (in_array($today, $dates, true) ? 'active' : (collect($dates)->contains(fn (string $date): bool => $date > $today) ? 'upcoming' : 'completed'));
        $dateStatuses = array_map(fn (string $date): array => ['date' => $date, 'status' => $booking->status === 'cancelled' ? 'cancelled' : ($date < $today ? 'completed' : ($date === $today ? 'active' : 'reserved'))], $dates);

        return ['id' => $booking->id, 'reference' => $booking->reference, 'userId' => $booking->user_id, 'user' => $booking->user_name_snapshot,
            'gender' => $booking->gender_category, 'dates' => $dates, 'dateStatuses' => $dateStatuses, 'placementStatus' => $placementStatus, 'days' => $booking->day_count, 'package' => $booking->package_code,
            'coins' => $booking->coins_charged, 'complimentary' => $booking->payment_status === SpotlightBookingService::COMPLIMENTARY, 'status' => $booking->status, 'paymentStatus' => $booking->payment_status,
            'createdAt' => $booking->created_at?->toIso8601String(), 'cancellationReason' => $booking->cancellation_reason];
    }
}
