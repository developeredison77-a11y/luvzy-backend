<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\SpotlightBooking;
use App\Models\SpotlightSetting;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Spotlight\SpotlightBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class SpotlightRealtimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('spotlight:announced-day');
    }

    public function test_a_boy_booking_that_covers_today_tells_the_girls_audience(): void
    {
        $boy = $this->member('boy');
        $this->wallet($boy, 500);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAs($boy)->postJson('/api/v1/spotlight/bookings', ['dates' => [$this->today(), $this->today(1)], 'idempotency_key' => 'realtime-booking-0001'])->assertCreated();

        $this->assertCount(1, Event::dispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->audienceRole === 'girl'));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === 0 && $e->audienceRole === 'girl' && $e->resources === ['spotlight']);
    }

    public function test_a_booking_for_later_dates_only_does_not_broadcast(): void
    {
        $boy = $this->member('boy');
        $this->wallet($boy, 500);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAs($boy)->postJson('/api/v1/spotlight/bookings', ['dates' => [$this->today(2)], 'idempotency_key' => 'realtime-booking-0002'])->assertCreated();

        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->audienceRole === 'girl');
    }

    public function test_admin_cancelling_a_complimentary_booking_tells_the_owner_and_the_opposite_audience(): void
    {
        $girl = $this->member('girl');
        $admin = $this->admin(['spotlight.view', 'spotlight.calendar.manage', 'spotlight.cancel', 'spotlight.refund']);
        $booking = app(SpotlightBookingService::class)->featureGirl($girl, [$this->today()], $admin);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAsAdmin($admin)->patch('/admin/spotlight/bookings/'.$booking->id.'/cancel', ['reason' => 'Team changed the pick.'])->assertRedirect();

        Event::assertDispatchedTimes(MemberPageUpdated::class, 2);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $girl->id && $e->audienceRole === null && $e->resources === ['spotlight', 'home', 'wallet']);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === 0 && $e->audienceRole === 'boy' && $e->resources === ['spotlight']);
    }

    public function test_admin_settings_change_tells_both_audiences(): void
    {
        $admin = $this->admin(['spotlight.view', 'spotlight.settings.manage']);
        $settings = SpotlightSetting::query()->findOrFail(1);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAsAdmin($admin)->post('/admin/spotlight/settings', [
            'enabled' => true, 'visible' => ! $settings->visible, 'pricing' => $settings->pricing,
            'minimum_days' => $settings->minimum_days, 'maximum_days' => $settings->maximum_days, 'advance_days' => $settings->advance_days,
            'timezone' => $settings->timezone, 'cancellation_policy' => $settings->cancellation_policy, 'reason' => 'Toggle for realtime test.',
        ])->assertRedirect();

        Event::assertDispatchedTimes(MemberPageUpdated::class, 2);
        foreach (['boy', 'girl'] as $audience) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === 0 && $e->audienceRole === $audience && $e->resources === ['spotlight']);
        }
    }

    public function test_day_rollover_announces_once_only_for_categories_with_a_booking_today_or_yesterday(): void
    {
        $this->travelTo(now('UTC')->setTime(12, 0));
        $girl = $this->member('girl');
        $admin = $this->admin(['spotlight.view', 'spotlight.calendar.manage']);
        app(SpotlightBookingService::class)->featureGirl($girl, [$this->today()], $admin);
        Event::fake([MemberPageUpdated::class]);

        // First run only records the day.
        Artisan::call('spotlight:announce-day');
        Event::assertNotDispatched(MemberPageUpdated::class);
        // Same day again: still nothing.
        Artisan::call('spotlight:announce-day');
        Event::assertNotDispatched(MemberPageUpdated::class);

        $this->travelTo(now('UTC')->addDay());
        Artisan::call('spotlight:announce-day');
        Event::assertDispatchedTimes(MemberPageUpdated::class, 1);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->audienceRole === 'boy' && $e->resources === ['spotlight']);

        Artisan::call('spotlight:announce-day');
        Event::assertDispatchedTimes(MemberPageUpdated::class, 1);
    }

    public function test_day_rollover_without_bookings_stays_silent(): void
    {
        $this->travelTo(now('UTC')->setTime(12, 0));
        Event::fake([MemberPageUpdated::class]);
        Artisan::call('spotlight:announce-day');
        $this->travelTo(now('UTC')->addDays(5));
        Artisan::call('spotlight:announce-day');

        Event::assertNotDispatched(MemberPageUpdated::class);
        $this->assertSame(0, SpotlightBooking::query()->count());
    }

    private function today(int $plusDays = 0): string
    {
        return now(SpotlightSetting::query()->value('timezone') ?: 'UTC')->addDays($plusDays)->toDateString();
    }

    private function member(string $gender): User
    {
        $user = User::factory()->acceptedHostTermsIf($gender === 'girl')->create(['status' => 'active', 'is_verified' => true]);
        $user->profile()->create(['account_type' => $gender, 'date_of_birth' => now('UTC')->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function wallet(User $user, int $balance): WalletAccount
    {
        return WalletAccount::query()->forceCreate(['user_id' => $user->getKey(), 'asset_type' => 'coins', 'unit_code' => 'COIN', 'balance_units' => $balance, 'is_active' => true]);
    }

    /** @param list<string> $permissions */
    private function admin(array $permissions): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Spotlight operator', 'email' => 'spotlight-rt@example.test', 'password' => Hash::make('secret-password'), 'is_active' => true]);
        $role = AdminRole::query()->create(['name' => 'Spotlight realtime', 'slug' => 'spotlight-realtime', 'is_system' => false]);
        $ids = collect($permissions)->map(fn (string $slug) => AdminPermission::query()->create(['name' => $slug, 'slug' => $slug, 'module' => 'spotlight'])->getKey());
        $role->permissions()->attach($ids);
        $admin->roles()->attach($role->getKey());

        return $admin;
    }
}
