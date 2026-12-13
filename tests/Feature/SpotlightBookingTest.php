<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\SpotlightBooking;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Spotlight\SpotlightBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class SpotlightBookingTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_boy_and_one_admin_chosen_girl_can_share_a_date_but_same_category_cannot_double_book(): void
    {
        $boy = $this->member('boy');
        $secondBoy = $this->member('boy');
        $girl = $this->member('girl');
        $boyWallet = $this->wallet($boy, 500);
        $this->wallet($secondBoy, 500);
        $date = now('UTC')->addDays(3)->toDateString();

        $this->actingAs($boy)->postJson('/api/v1/spotlight/bookings', ['dates' => [$date], 'idempotency_key' => 'boy-booking-request-0001'])->assertCreated()
            ->assertJsonPath('data.gender_category', 'boy')->assertJsonPath('data.coins_charged', 150)
            // The fresh booking must carry its status fields; the website renders them straight after booking.
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.payment_status', 'paid');
        $this->actingAsAdmin($this->adminWithPermissions(['spotlight.view', 'spotlight.calendar.manage']))
            ->post('/admin/spotlight/featured-girls', ['user_id' => $girl->id, 'dates' => [$date], 'reason' => 'Chosen by the LUVZY team.'])->assertRedirect()->assertSessionHas('success');
        $this->actingAs($secondBoy)->postJson('/api/v1/spotlight/bookings', ['dates' => [$date], 'idempotency_key' => 'boy-booking-request-0002'])->assertUnprocessable()->assertJsonValidationErrors('dates');

        $this->assertSame(350, (int) $boyWallet->fresh()->balance_units);
        $this->assertDatabaseCount('spotlight_bookings', 2);
        $this->assertDatabaseCount('wallet_ledger_entries', 1);
        $this->assertDatabaseHas('spotlight_slots', ['spotlight_date' => $date, 'gender_category' => 'boy', 'status' => 'reserved']);
        $this->assertDatabaseHas('spotlight_slots', ['spotlight_date' => $date, 'gender_category' => 'girl', 'status' => 'reserved']);
    }

    public function test_replaying_the_same_request_returns_the_original_booking_without_a_second_debit(): void
    {
        $member = $this->member('boy');
        $wallet = $this->wallet($member, 500);
        $payload = ['dates' => [now('UTC')->addDays(4)->toDateString()], 'idempotency_key' => str_repeat('s', 100)];

        $first = $this->actingAs($member)->postJson('/api/v1/spotlight/bookings', $payload)->assertCreated();
        $second = $this->postJson('/api/v1/spotlight/bookings', $payload)->assertCreated();

        $this->assertSame($first->json('data.reference'), $second->json('data.reference'));
        $this->assertSame(350, (int) $wallet->fresh()->balance_units);
        $this->assertSame(1, SpotlightBooking::query()->count());
        $this->assertSame(1, WalletLedgerEntry::query()->count());
    }

    public function test_insufficient_coin_balance_does_not_create_a_booking_or_reserve_any_date(): void
    {
        $member = $this->member('boy');
        $wallet = $this->wallet($member, 100);
        $date = now('UTC')->addDays(5)->toDateString();

        $this->actingAs($member)->postJson('/api/v1/spotlight/bookings', ['dates' => [$date], 'idempotency_key' => 'insufficient-spotlight-0001'])
            ->assertUnprocessable()->assertJsonValidationErrors('coins')->assertJsonPath('toast.type', 'warning');

        $this->assertSame(100, (int) $wallet->fresh()->balance_units);
        $this->assertDatabaseCount('spotlight_bookings', 0);
        $this->assertDatabaseCount('spotlight_slots', 0);
        $this->assertDatabaseCount('wallet_ledger_entries', 0);
    }

    public function test_server_uses_configured_packages_for_consecutive_and_custom_dates(): void
    {
        $member = $this->member('boy');
        $first = now('UTC')->addDays(8)->toDateString();
        $threeDays = [$first, now('UTC')->addDays(9)->toDateString(), now('UTC')->addDays(10)->toDateString()];
        $custom = [$first, now('UTC')->addDays(11)->toDateString()];

        $this->actingAs($member)->postJson('/api/v1/spotlight/quote', ['dates' => $threeDays])->assertOk()
            ->assertJsonPath('package', 'three_day')->assertJsonPath('coins', 400)
            ->assertJsonPath('daily_rate', 150)->assertJsonPath('discount_coins', 50);
        $this->postJson('/api/v1/spotlight/quote', ['dates' => $custom])->assertOk()
            ->assertJsonPath('package', 'custom')->assertJsonPath('coins', 300);
    }

    public function test_past_dates_and_underage_or_unverified_profiles_cannot_book(): void
    {
        $member = $this->member('boy');
        $this->wallet($member, 500);
        $this->actingAs($member)->postJson('/api/v1/spotlight/bookings', ['dates' => [now('UTC')->subDay()->toDateString()], 'idempotency_key' => 'past-spotlight-request-0001'])->assertUnprocessable();

        $minor = $this->member('boy', now('UTC')->subYears(17)->toDateString());
        $this->wallet($minor, 500);
        $this->actingAs($minor)->postJson('/api/v1/spotlight/bookings', ['dates' => [now('UTC')->addDays(9)->toDateString()], 'idempotency_key' => 'minor-spotlight-request-0001'])->assertUnprocessable()->assertJsonValidationErrors('profile');

        $unverified = $this->member('girl');
        $unverified->forceFill(['is_verified' => false])->save();
        $this->wallet($unverified, 500);
        $this->actingAs($unverified)->postJson('/api/v1/spotlight/bookings', ['dates' => [now('UTC')->addDays(10)->toDateString()], 'idempotency_key' => 'unverified-spotlight-0001'])
            ->assertForbidden()->assertJsonPath('code', 'verification_pending');
        $this->assertDatabaseMissing('spotlight_bookings', ['user_id' => $unverified->id]);
    }

    public function test_admin_cancellation_refunds_once_and_releases_the_booked_dates(): void
    {
        $member = $this->member('boy');
        $wallet = $this->wallet($member, 500);
        $date = now('UTC')->addDays(12)->toDateString();
        $bookingResponse = $this->actingAs($member)->postJson('/api/v1/spotlight/bookings', ['dates' => [$date], 'idempotency_key' => 'refundable-spotlight-0001'])->assertCreated();
        $reference = $bookingResponse->json('data.reference');
        $booking = SpotlightBooking::query()->where('reference', $reference)->firstOrFail();

        $admin = $this->adminWithPermissions(['spotlight.view', 'spotlight.cancel', 'spotlight.refund']);
        $this->assertTrue($admin->hasPermission('spotlight.cancel'));
        $this->actingAsAdmin($admin)->patch('/admin/spotlight/bookings/'.$booking->id.'/cancel', ['reason' => 'Platform scheduling conflict.'])
            ->assertRedirect()->assertSessionHas('success');
        $this->patch('/admin/spotlight/bookings/'.$booking->id.'/cancel', ['reason' => 'Platform scheduling conflict.'])->assertRedirect();

        $this->assertSame(500, (int) $wallet->fresh()->balance_units);
        $this->assertSame(2, WalletLedgerEntry::query()->count());
        $this->assertDatabaseHas('spotlight_bookings', ['id' => $booking->id, 'status' => 'cancelled', 'payment_status' => 'refunded']);
        $this->assertDatabaseHas('spotlight_slots', ['spotlight_date' => $date, 'gender_category' => 'boy', 'status' => 'available', 'booking_id' => null]);
        $this->assertDatabaseCount('spotlight_admin_events', 1);
    }

    public function test_spotlight_view_permission_does_not_grant_settings_or_calendar_management(): void
    {
        $member = $this->member('boy');
        $this->wallet($member, 500);
        $this->actingAs($member)->postJson('/api/v1/spotlight/bookings', [
            'dates' => [now('UTC')->addDays(4)->toDateString()],
            'idempotency_key' => 'admin-list-upcoming-spotlight-0001',
        ])->assertCreated();
        $admin = $this->adminWithPermissions(['spotlight.view']);

        $this->actingAsAdmin($admin)->get('/admin/spotlight?tab=bookings&status=upcoming')->assertOk()->assertInertia(fn ($page) => $page
            ->where('can.viewAnalytics', false)
            ->where('metrics', null)
            ->where('trend', [])
            ->has('bookings.data', 1)
            ->where('bookings.data.0.placementStatus', 'upcoming'));
        $this->post('/admin/spotlight/settings')->assertForbidden();
        $this->post('/admin/spotlight/calendar/blocks')->assertForbidden();
    }

    public function test_current_spotlight_shows_only_the_other_gender_during_its_paid_date(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $date = now('UTC')->addDays(15)->toDateString();
        app(SpotlightBookingService::class)->featureGirl($girl, [$date], $this->adminWithPermissions(['spotlight.view']));

        Carbon::setTestNow(Carbon::parse($date.' 12:00:00', 'UTC'));
        $this->actingAs($boy)->getJson('/api/v1/spotlight/current')->assertOk()
            ->assertJsonPath('data.id', $girl->id)->assertJsonPath('data.gender_category', 'girl')->assertJsonPath('data.verified', true);
        $this->actingAs($girl)->getJson('/api/v1/spotlight/current')->assertOk()->assertJsonPath('data', null);
        Carbon::setTestNow();
    }

    public function test_availability_names_the_booker_of_reserved_days_with_minimal_fields(): void
    {
        $viewer = $this->member('boy');
        $other = $this->member('boy');
        $other->forceFill(['name' => 'Rohan Mehta'])->save();
        $this->wallet($viewer, 500);
        $this->wallet($other, 500);
        $mine = now('UTC')->addDays(3)->toDateString();
        $theirs = now('UTC')->addDays(5)->toDateString();
        $free = now('UTC')->addDays(4)->toDateString();
        $blocked = now('UTC')->addDays(6)->toDateString();
        $this->actingAs($viewer)->postJson('/api/v1/spotlight/bookings', ['dates' => [$mine], 'idempotency_key' => 'availability-mine-0000001'])->assertCreated();
        $this->actingAs($other)->postJson('/api/v1/spotlight/bookings', ['dates' => [$theirs], 'idempotency_key' => 'availability-theirs-00001'])->assertCreated();
        DB::table('spotlight_slots')->insert(['spotlight_date' => $blocked, 'gender_category' => 'boy', 'status' => 'blocked', 'created_at' => now(), 'updated_at' => now()]);

        $days = collect($this->actingAs($viewer)->getJson("/api/v1/spotlight/availability?from={$mine}&to={$blocked}")->assertOk()->json('data'))->keyBy('date');

        $this->assertSame(['name' => $viewer->name, 'is_you' => true], $days[$mine]['booked_by']);
        $this->assertSame(['name' => 'Rohan Mehta', 'is_you' => false], $days[$theirs]['booked_by']);
        $this->assertSame(['name', 'is_you'], array_keys($days[$theirs]['booked_by']));
        $this->assertSame(['date', 'status'], array_keys($days[$free]));
        $this->assertSame(['date', 'status'], array_keys($days[$blocked]));
        $this->assertSame('blocked', $days[$blocked]['status']);
        $this->assertSame('reserved', $days[$theirs]['status']);
    }

    public function test_availability_falls_back_when_the_booker_account_is_deleted_and_ignores_cancelled_bookings(): void
    {
        $viewer = $this->member('boy');
        $gone = $this->member('boy');
        $gone->forceFill(['name' => 'Gone Member'])->save();
        $this->wallet($gone, 500);
        $date = now('UTC')->addDays(3)->toDateString();
        $this->actingAs($gone)->postJson('/api/v1/spotlight/bookings', ['dates' => [$date], 'idempotency_key' => 'availability-gone-000001'])->assertCreated();
        $gone->delete();

        $days = collect($this->actingAs($viewer)->getJson("/api/v1/spotlight/availability?from={$date}&to={$date}")->assertOk()->json('data'))->keyBy('date');
        $this->assertSame(['name' => 'Gone Member', 'is_you' => false], $days[$date]['booked_by']);

        SpotlightBooking::query()->update(['user_name_snapshot' => '']);
        $days = collect($this->getJson("/api/v1/spotlight/availability?from={$date}&to={$date}")->json('data'))->keyBy('date');
        $this->assertSame(['name' => 'A LUVZY member', 'is_you' => false], $days[$date]['booked_by']);

        SpotlightBooking::query()->update(['status' => 'cancelled']);
        $days = collect($this->getJson("/api/v1/spotlight/availability?from={$date}&to={$date}")->json('data'))->keyBy('date');
        $this->assertArrayNotHasKey('booked_by', $days[$date]);
    }

    public function test_a_new_booking_notifies_only_the_buyer_once_and_replays_and_failures_notify_nobody(): void
    {
        $buyer = $this->member('boy');
        $other = $this->member('boy');
        $girl = $this->member('girl');
        $this->wallet($buyer, 500);
        $this->wallet($other, 100);
        $dates = [now('UTC')->addDays(3)->toDateString(), now('UTC')->addDays(4)->toDateString(), now('UTC')->addDays(5)->toDateString()];
        $payload = ['dates' => $dates, 'idempotency_key' => 'notify-booking-request-001'];

        $this->actingAs($buyer)->postJson('/api/v1/spotlight/bookings', $payload)->assertCreated()->assertJsonPath('message', 'Your Featured Spotlight is booked.');
        $this->postJson('/api/v1/spotlight/bookings', $payload)->assertCreated();
        // Insufficient coins and an unavailable date: no booking, no notification.
        $this->actingAs($other)->postJson('/api/v1/spotlight/bookings', ['dates' => [now('UTC')->addDays(10)->toDateString()], 'idempotency_key' => 'notify-booking-poor-0001'])->assertUnprocessable();
        $this->postJson('/api/v1/spotlight/bookings', ['dates' => [$dates[0]], 'idempotency_key' => 'notify-booking-taken-001'])->assertUnprocessable();

        $booking = SpotlightBooking::query()->firstOrFail();
        $rows = UserNotification::query()->where('type', 'spotlight.booked')->get();
        $this->assertCount(1, $rows);
        $this->assertSame($buyer->getKey(), $rows[0]->user_id);
        $this->assertSame('Featured Spotlight booked', $rows[0]->title);
        $this->assertSame(SpotlightBooking::query()->value('id'), $rows[0]->data['booking_id']);
        $this->assertSame($dates, $rows[0]->data['dates']);
        $this->assertStringContainsString(Carbon::parse($dates[0])->format('M j').', '.Carbon::parse($dates[1])->format('M j').' and '.Carbon::parse($dates[2])->format('M j'), $rows[0]->message);
        $this->assertStringContainsString($booking->coins_charged.' coins', $rows[0]->message);
        $this->assertSame(0, UserNotification::query()->whereIn('user_id', [$other->getKey(), $girl->getKey()])->count());
        $this->assertSame(1, UserNotification::query()->count());
    }

    private function member(string $gender, ?string $dateOfBirth = null): User
    {
        $user = User::factory()->acceptedHostTermsIf($gender === 'girl')->create(['status' => 'active', 'is_verified' => true]);
        $user->profile()->create(['account_type' => $gender, 'date_of_birth' => $dateOfBirth ?? now('UTC')->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function wallet(User $user, int $balance): WalletAccount
    {
        return WalletAccount::query()->forceCreate(['user_id' => $user->getKey(), 'asset_type' => 'coins', 'unit_code' => 'COIN', 'balance_units' => $balance, 'is_active' => true]);
    }

    /** @param list<string> $permissions */
    private function adminWithPermissions(array $permissions): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Spotlight operator', 'email' => 'spotlight-operator@example.test', 'password' => Hash::make('secret-password'), 'is_active' => true]);
        $role = AdminRole::query()->create(['name' => 'Spotlight operations', 'slug' => 'spotlight-operations', 'is_system' => false]);
        $permissionIds = collect($permissions)->map(fn (string $slug) => AdminPermission::query()->create(['name' => $slug, 'slug' => $slug, 'module' => 'spotlight'])->getKey());
        $role->permissions()->attach($permissionIds);
        $admin->roles()->attach($role->getKey());

        return $admin;
    }
}
