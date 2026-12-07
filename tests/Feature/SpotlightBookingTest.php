<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\SpotlightBooking;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Spotlight\SpotlightBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
