<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminSpotlightIndexRequest;
use App\Http\Requests\Admin\UpdateSpotlightSettingsRequest;
use App\Models\SpotlightBooking;
use App\Models\SpotlightSetting;
use App\Services\Admin\AdminAuditService;
use App\Services\Spotlight\SpotlightBookingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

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

        return back()->with('success', 'Spotlight settings updated. Existing confirmed bookings remain unchanged.');
    }

    public function block(Request $request, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'gender' => ['required', 'in:boy,girl'], 'reason' => ['required', 'string', 'min:5', 'max:255']]);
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
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);
        DB::transaction(function () use ($request, $booking, $service, $audit, $data): void {
            $cancelled = $service->cancel($booking, $request->user('admin'), $data['reason']);
            $audit->record($request, 'spotlight.booking_cancelled_refunded', 'succeeded', $request->user('admin'), SpotlightBooking::class, $cancelled->getKey(), $data['reason'], ['status' => $booking->status, 'coins' => $booking->coins_charged], ['status' => $cancelled->status, 'payment_status' => $cancelled->payment_status, 'coins_refunded' => $cancelled->coins_charged]);
        });

        return back()->with('success', 'Booking cancelled and coins refunded.');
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
            'coins' => $booking->coins_charged, 'status' => $booking->status, 'paymentStatus' => $booking->payment_status,
            'createdAt' => $booking->created_at?->toIso8601String(), 'cancellationReason' => $booking->cancellation_reason];
    }
}
