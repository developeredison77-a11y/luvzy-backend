<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Website;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Website\BookSpotlightRequest;
use App\Models\SpotlightBooking;
use App\Models\SpotlightSetting;
use App\Models\UserProfile;
use App\Models\WalletAccount;
use App\Services\Calls\CalleeReachability;
use App\Services\Spotlight\SpotlightAudienceNotifier;
use App\Services\Spotlight\SpotlightBookingService;
use App\Support\MemberPhoto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class SpotlightController extends Controller
{
    public function __construct(private readonly SpotlightBookingService $bookings) {}

    public function settings(Request $request): JsonResponse
    {
        $settings = $this->bookings->settings();
        $canBook = $request->user()->loadMissing('profile')->profile?->account_type === 'boy';

        return response()->json(['can_book' => $canBook, 'enabled' => $settings->enabled, 'visible' => $settings->visible, 'pricing' => $settings->pricing,
            'minimum_days' => $settings->minimum_days, 'maximum_days' => $settings->maximum_days, 'advance_days' => $settings->advance_days,
            'timezone' => $settings->timezone, 'cancellation_policy' => $settings->cancellation_policy]);
    }

    public function availability(Request $request): JsonResponse
    {
        $validated = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        if (Carbon::parse($validated['from'])->diffInDays(Carbon::parse($validated['to'])) > 365) {
            throw ValidationException::withMessages(['to' => __('errors.spotlight.availability_range')]);
        }
        $category = $this->bookings->eligibleCategory($request->user());
        $slots = DB::table('spotlight_slots')->where('gender_category', $category)->whereBetween('spotlight_date', [$validated['from'], $validated['to']])->get()->keyBy('spotlight_date');
        // One query for the window: who holds each confirmed-booked date. Only the display name leaves the server.
        $bookers = DB::table('spotlight_booking_dates')->join('spotlight_bookings', 'spotlight_bookings.id', '=', 'spotlight_booking_dates.booking_id')
            ->leftJoin('users', 'users.id', '=', 'spotlight_bookings.user_id')
            ->whereDate('spotlight_booking_dates.spotlight_date', '>=', $validated['from'])->whereDate('spotlight_booking_dates.spotlight_date', '<=', $validated['to'])
            ->where('spotlight_bookings.gender_category', $category)->where('spotlight_bookings.status', 'confirmed')
            ->get(['spotlight_booking_dates.spotlight_date as date', 'spotlight_bookings.user_id as booker_id', 'users.name as current_name', 'spotlight_bookings.user_name_snapshot as snapshot_name'])
            ->keyBy(fn ($row) => substr((string) $row->date, 0, 10));
        $viewerId = (int) $request->user()->getKey();
        $today = now($this->bookings->settings()->timezone ?: 'UTC')->toDateString();
        $lastAllowedDate = now($this->bookings->settings()->timezone ?: 'UTC')->addDays($this->bookings->settings()->advance_days)->toDateString();
        $result = [];
        for ($date = Carbon::parse($validated['from'], 'UTC'); $date->toDateString() <= $validated['to']; $date->addDay()) {
            $key = $date->toDateString();
            $slot = $slots->get($key);
            $status = $key < $today ? 'past' : ($key > $lastAllowedDate ? 'outside_window' : ($slot?->status === 'blocked' ? 'blocked' : ($slot?->status === 'reserved' || $bookers->has($key) ? 'reserved' : 'available')));
            $day = ['date' => $key, 'status' => $status];
            $booker = $bookers->get($key);
            if ($status === 'reserved' && $booker !== null) {
                $name = trim((string) ($booker->current_name ?: $booker->snapshot_name));
                $day['booked_by'] = ['name' => $name !== '' ? $name : __('spotlight.api.booked_by_fallback'), 'is_you' => $booker->booker_id !== null && (int) $booker->booker_id === $viewerId];
            }
            $result[] = $day;
        }

        return response()->json(['gender_category' => $category, 'data' => $result]);
    }

    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate(['dates' => ['required', 'array', 'min:1', 'max:30'], 'dates.*' => ['required', 'date_format:Y-m-d', 'distinct']]);
        $dates = array_values(array_unique($data['dates']));
        sort($dates);
        $setting = $this->bookings->settings();
        $category = $this->bookings->eligibleBookingCategory($request->user());
        $this->assertDatesAvailable($dates, $category, $setting);
        [$package, $coins, $snapshot] = $this->bookings->price($dates, $setting);
        $balance = (int) WalletAccount::query()->where('user_id', $request->user()->getKey())->where('asset_type', 'coins')->where('unit_code', 'COIN')->value('balance_units');

        return response()->json(['dates' => $dates, 'day_count' => count($dates), 'package' => $package, 'coins' => $coins,
            'daily_rate' => $snapshot['daily_rate'], 'discount_coins' => $snapshot['discount_coins'], 'balance' => $balance,
            'missing_coins' => max(0, $coins - $balance), 'remaining_balance' => max(0, $balance - $coins), 'pricing_snapshot' => $snapshot]);
    }

    public function store(BookSpotlightRequest $request): JsonResponse
    {
        $booking = $this->bookings->book($request->user(), $request->validated('dates'), $request->validated('idempotency_key'));
        // A booking that covers today puts the buyer on the opposite role's home now; later dates change nothing visible yet.
        $today = now($this->bookings->settings()->timezone ?: 'UTC')->toDateString();
        if ($booking->dates->contains(fn ($day): bool => $day->spotlight_date->toDateString() === $today)) {
            app(SpotlightAudienceNotifier::class)->announce((string) $booking->gender_category, ['spotlight']);
        }
        $balance = (int) WalletAccount::query()->where('user_id', $request->user()->getKey())->where('asset_type', 'coins')->where('unit_code', 'COIN')->value('balance_units');

        return response()->json(['message' => __('spotlight.api.booked'), 'data' => $this->bookingPayload($booking), 'wallet_balance' => $balance], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $rows = SpotlightBooking::query()->with('dates')->where('user_id', $request->user()->getKey())->latest()->paginate(20);

        return response()->json(['data' => $rows->getCollection()->map(fn (SpotlightBooking $booking) => $this->bookingPayload($booking)), 'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]]);
    }

    public function current(Request $request): JsonResponse
    {
        $viewerType = $request->user()->loadMissing('profile')->profile?->account_type;
        if (! in_array($viewerType, ['boy', 'girl'], true)) {
            return response()->json(['data' => null]);
        }
        abort_unless($request->user()->status === 'active' && $request->user()->loadMissing('profile')->meetsAgeRule(), 403);
        $category = $viewerType === 'girl' ? 'boy' : 'girl';
        $booking = SpotlightBooking::query()->with(['dates', 'user.profile'])
            ->where('gender_category', $category)->where('status', 'confirmed')->whereHas('dates', fn (Builder $query) => $query->whereDate('spotlight_date', now($this->bookings->settings()->timezone ?: 'UTC')->toDateString()))
            ->whereHas('user', fn (Builder $query) => $query->where(fn (Builder $eligible) => $eligible->where('is_paid_host', false)->orWhereHas('hostCallPlan')))
            ->whereHas('user', fn (Builder $query) => $query->where('status', 'active')->where('is_verified', true)->whereHas('profile', fn (Builder $profile) => UserProfile::whereAgeAllowed($profile->where('account_type', $category))->whereNotNull('city')->whereRaw("TRIM(city) <> ''")))
            ->orderBy('created_at')->first();
        if (! $booking) {
            return response()->json(['data' => null]);
        }
        $blocked = DB::table('user_interactions')->where('type', 'block')->where(function ($query) use ($request, $booking): void {
            $query->where(fn ($pair) => $pair->where('user_id', $request->user()->getKey())->where('target_user_id', $booking->user_id))
                ->orWhere(fn ($pair) => $pair->where('user_id', $booking->user_id)->where('target_user_id', $request->user()->getKey()));
        })->exists();
        if ($blocked) {
            return response()->json(['data' => null]);
        }

        return response()->json(['data' => $this->publicProfilePayload($booking)]);
    }

    public function photo(Request $request, SpotlightBooking $booking): Response
    {
        $this->assertBookingCurrentlyVisible($request, $booking);
        abort_unless($booking->user?->profile_image_path, 404);
        $path = $booking->user->profile_image_path;
        abort_unless(Storage::disk('local')->exists($path), 404);

        return MemberPhoto::response($request, $path);
    }

    private function assertDatesAvailable(array $dates, string $category, SpotlightSetting $settings): void
    {
        if (! $settings->enabled || ! $settings->visible || count($dates) < $settings->minimum_days || count($dates) > $settings->maximum_days) {
            throw ValidationException::withMessages(['dates' => __('errors.spotlight.dates_not_bookable')]);
        }
        $timezone = $settings->timezone ?: 'UTC';
        $lastDate = now($timezone)->addDays($settings->advance_days)->toDateString();
        foreach ($dates as $date) {
            if ($date < now($timezone)->toDateString() || $date > $lastDate) {
                throw ValidationException::withMessages(['dates' => __('errors.spotlight.dates_outside_window')]);
            }
        }
        $slots = DB::table('spotlight_slots')->where('gender_category', $category)->whereIn('spotlight_date', $dates)->get()->keyBy('spotlight_date');
        foreach ($dates as $date) {
            if ($slots->get($date)?->status === 'blocked' || $slots->get($date)?->status === 'reserved') {
                throw ValidationException::withMessages(['dates' => __('errors.spotlight.dates_taken')]);
            }
        }
        $occupied = DB::table('spotlight_booking_dates')->join('spotlight_bookings', 'spotlight_bookings.id', '=', 'spotlight_booking_dates.booking_id')
            ->whereIn('spotlight_booking_dates.spotlight_date', $dates)->where('spotlight_bookings.gender_category', $category)->where('spotlight_bookings.status', 'confirmed')->exists();
        if ($occupied) {
            throw ValidationException::withMessages(['dates' => __('errors.spotlight.dates_taken')]);
        }
    }

    private function bookingPayload(SpotlightBooking $booking): array
    {
        return ['reference' => $booking->reference, 'gender_category' => $booking->gender_category, 'dates' => $booking->dates->pluck('spotlight_date')->map(fn ($date) => $date->toDateString())->all(),
            'day_count' => $booking->day_count, 'package' => $booking->package_code, 'coins_charged' => $booking->coins_charged,
            'pricing_snapshot' => $booking->pricing_snapshot, 'status' => $booking->status, 'payment_status' => $booking->payment_status, 'created_at' => $booking->created_at?->toIso8601String()];
    }

    private function publicProfilePayload(SpotlightBooking $booking): array
    {
        $user = $booking->user;
        $profile = $user?->profile;

        return ['id' => $user?->getKey() ?? 0, 'booking_reference' => $booking->reference, 'name' => $user?->name ?? $booking->user_name_snapshot,
            'age' => $user?->displayAge(), 'city' => $profile?->city ?? '', 'bio' => $profile?->bio ?? '', 'work' => $profile?->occupation ?? '',
            'interests' => $profile?->interests ?? [], 'gender_category' => $booking->gender_category,
            'online' => $booking->gender_category === 'boy' || ($user !== null && app(CalleeReachability::class)->isReachable($user)), 'verified' => (bool) $user?->is_verified,
            'photo' => MemberPhoto::route('api.website.spotlight.photo', $user, ['booking' => $booking]),
            'starts_at' => $booking->dates->first()?->spotlight_date?->toDateString(), 'dates' => $booking->dates->pluck('spotlight_date')->map(fn ($date) => $date->toDateString())->all()];
    }

    private function assertBookingCurrentlyVisible(Request $request, SpotlightBooking $booking): void
    {
        abort_unless($booking->status === 'confirmed' && $booking->dates()->whereDate('spotlight_date', now($this->bookings->settings()->timezone ?: 'UTC')->toDateString())->exists(), 404);
        $viewer = $request->user()->loadMissing('profile');
        $target = $booking->user?->loadMissing(['profile', 'hostCallPlan']);
        abort_unless($viewer->status === 'active' && in_array($viewer->profile?->account_type, ['boy', 'girl'], true)
            && $viewer->meetsAgeRule()
            && $booking->gender_category === ($viewer->profile->account_type === 'girl' ? 'boy' : 'girl')
            && $target?->status === 'active' && $target?->is_verified
            && $target->meetsAgeRule() && trim((string) $target->profile?->city) !== ''
            && (! $target->is_paid_host || $target->hostCallPlan !== null), 404);
        $blocked = DB::table('user_interactions')->where('type', 'block')->where(function ($query) use ($viewer, $target): void {
            $query->where(fn ($pair) => $pair->where('user_id', $viewer->getKey())->where('target_user_id', $target->getKey()))
                ->orWhere(fn ($pair) => $pair->where('user_id', $target->getKey())->where('target_user_id', $viewer->getKey()));
        })->exists();
        abort_if($blocked, 404);
    }
}
