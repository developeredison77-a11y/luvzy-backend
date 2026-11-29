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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Girls cannot buy Featured Spotlight; the LUVZY team features them from the admin panel. */
final class SpotlightFeaturedGirlsTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'Featured Spotlight for girls is chosen by the LUVZY team.';

    public function test_a_girl_gets_403_on_quote_and_booking_and_is_not_charged(): void
    {
        $girl = $this->member('girl');
        $wallet = $this->wallet($girl, 500);
        $date = now('UTC')->addDays(3)->toDateString();

        $this->actingAs($girl)->postJson('/api/v1/spotlight/quote', ['dates' => [$date]])->assertForbidden()->assertJsonPath('message', self::MESSAGE);
        $this->postJson('/api/v1/spotlight/bookings', ['dates' => [$date], 'idempotency_key' => 'girl-booking-request-0001'])->assertForbidden()->assertJsonPath('message', self::MESSAGE);

        $this->assertSame(500, (int) $wallet->fresh()->balance_units);
        $this->assertDatabaseCount('spotlight_bookings', 0);
        $this->assertDatabaseCount('spotlight_slots', 0);
        $this->assertDatabaseCount('wallet_ledger_entries', 0);
    }

    public function test_a_boy_can_still_quote_and_book(): void
    {
        $boy = $this->member('boy');
        $this->wallet($boy, 500);
        $date = now('UTC')->addDays(3)->toDateString();

        $this->actingAs($boy)->postJson('/api/v1/spotlight/quote', ['dates' => [$date]])->assertOk()->assertJsonPath('coins', 150);
        $this->postJson('/api/v1/spotlight/bookings', ['dates' => [$date], 'idempotency_key' => 'boy-booking-request-0001'])->assertCreated();
    }

    public function test_a_girl_replaying_a_previous_booking_idempotency_key_still_gets_403(): void
    {
        $girl = $this->member('girl');
        $girlWallet = $this->wallet($girl, 500);
        $date = now('UTC')->addDays(3)->toDateString();
        $key = 'replayed-booking-key-0001';
        $legacy = SpotlightBooking::query()->create([
            'reference' => 'SPLEGACY0000000000001', 'user_id' => $girl->id, 'user_name_snapshot' => $girl->name, 'gender_category' => 'girl',
            'idempotency_key' => $key, 'package_code' => 'one_day', 'day_count' => 1, 'coins_charged' => 150, 'payment_status' => 'paid',
            'pricing_snapshot' => [], 'debit_ledger_key' => 'spotlight:legacy:1',
        ]);
        $legacy->dates()->create(['spotlight_date' => $date]);

        $this->actingAs($girl)->postJson('/api/v1/spotlight/bookings', ['dates' => [$date], 'idempotency_key' => $key])
            ->assertForbidden()->assertJsonPath('message', self::MESSAGE);

        $this->assertSame(500, (int) $girlWallet->fresh()->balance_units);
        $this->assertDatabaseCount('spotlight_bookings', 1);
    }

    public function test_settings_can_book_is_false_for_a_girl_and_true_for_a_boy(): void
    {
        $this->actingAs($this->member('girl'))->getJson('/api/v1/spotlight')->assertOk()
            ->assertJsonPath('can_book', false)->assertJsonPath('enabled', true)->assertJsonPath('pricing.one_day', 150);
        $this->actingAs($this->member('boy'))->getJson('/api/v1/spotlight')->assertOk()->assertJsonPath('can_book', true);
    }

    public function test_admin_features_a_girl_for_free_and_boys_see_her_on_that_date(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $dates = [now('UTC')->addDays(2)->toDateString(), now('UTC')->addDays(3)->toDateString()];
        $admin = $this->admin(['spotlight.view', 'spotlight.calendar.manage']);

        $this->actingAsAdmin($admin)->post('/admin/spotlight/featured-girls', ['user_id' => $girl->id, 'dates' => $dates, 'reason' => 'Chosen by the LUVZY team.'])
            ->assertRedirect()->assertSessionHas('success');

        $booking = SpotlightBooking::query()->with('dates')->firstOrFail();
        $this->assertSame($girl->id, $booking->user_id);
        $this->assertSame('girl', $booking->gender_category);
        $this->assertSame(0, $booking->coins_charged);
        $this->assertSame('complimentary', $booking->payment_status);
        $this->assertSame('confirmed', $booking->status);
        $this->assertSame('admin', $booking->package_code);
        $this->assertSame($admin->id, $booking->pricing_snapshot['admin_id']);
        $this->assertSame($dates, $booking->dates->pluck('spotlight_date')->map(fn ($date) => $date->toDateString())->all());
        $this->assertDatabaseCount('wallet_ledger_entries', 0);
        $this->assertDatabaseCount('wallet_accounts', 0);
        $this->assertDatabaseHas('spotlight_slots', ['spotlight_date' => $dates[0], 'gender_category' => 'girl', 'status' => 'reserved', 'booking_id' => $booking->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'spotlight.girl_featured', 'subject_id' => (string) $booking->id]);

        Carbon::setTestNow(Carbon::parse($dates[1].' 12:00:00', 'UTC'));
        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/spotlight/current')->assertOk()
            ->assertJsonPath('data.id', $girl->id)->assertJsonPath('data.gender_category', 'girl');
        Carbon::setTestNow();
    }

    public function test_validation_rejects_ineligible_members_and_unavailable_dates(): void
    {
        $admin = $this->admin(['spotlight.view', 'spotlight.calendar.manage']);
        $girl = $this->member('girl');
        $date = now('UTC')->addDays(5)->toDateString();
        $post = fn (array $override = []) => $this->actingAsAdmin($admin)->from('/admin/spotlight')
            ->post('/admin/spotlight/featured-girls', array_merge(['user_id' => $girl->id, 'dates' => [$date], 'reason' => 'Chosen by the LUVZY team.'], $override));

        $post(['user_id' => $this->member('boy')->id])->assertSessionHasErrors('user_id');
        $inactive = $this->member('girl');
        $inactive->forceFill(['status' => 'suspended'])->save();
        $post(['user_id' => $inactive->id])->assertSessionHasErrors('user_id');
        $unverified = $this->member('girl');
        $unverified->forceFill(['is_verified' => false])->save();
        $post(['user_id' => $unverified->id])->assertSessionHasErrors('user_id');
        $noCity = $this->member('girl');
        $noCity->profile()->update(['city' => '']);
        $post(['user_id' => $noCity->id])->assertSessionHasErrors('user_id');
        $planless = $this->member('girl');
        $planless->forceFill(['is_paid_host' => true, 'host_call_plan_id' => null])->save();
        $post(['user_id' => $planless->id])->assertSessionHasErrors('user_id');
        $post(['dates' => [now('UTC')->subDay()->toDateString()]])->assertSessionHasErrors('dates');
        $post(['dates' => [now('UTC')->addDays(500)->toDateString()]])->assertSessionHasErrors('dates');
        $post(['reason' => ''])->assertSessionHasErrors('reason');

        $blocked = now('UTC')->addDays(6)->toDateString();
        $this->actingAsAdmin($admin)->post('/admin/spotlight/calendar/blocks', ['date' => $blocked, 'gender' => 'girl', 'reason' => 'Holiday block'])->assertRedirect();
        $post(['dates' => [$blocked]])->assertSessionHasErrors('dates');

        $post()->assertSessionHasNoErrors();
        $other = $this->member('girl');
        $post(['user_id' => $other->id])->assertSessionHasErrors('dates');
        $this->assertDatabaseCount('spotlight_bookings', 1);
    }

    public function test_admin_without_the_permission_gets_403(): void
    {
        $girl = $this->member('girl');
        $admin = $this->admin(['spotlight.view']);

        $this->actingAsAdmin($admin)->post('/admin/spotlight/featured-girls', ['user_id' => $girl->id, 'dates' => [now('UTC')->addDay()->toDateString()], 'reason' => 'Chosen by the LUVZY team.'])->assertForbidden();
        $this->get('/admin/spotlight/girls?search=an')->assertForbidden();
        $this->assertDatabaseCount('spotlight_bookings', 0);
    }

    public function test_cancelling_a_complimentary_booking_creates_no_ledger_entry_and_frees_the_date(): void
    {
        $girl = $this->member('girl');
        $date = now('UTC')->addDays(4)->toDateString();
        $admin = $this->admin(['spotlight.view', 'spotlight.calendar.manage', 'spotlight.cancel', 'spotlight.refund']);
        $this->actingAsAdmin($admin)->post('/admin/spotlight/featured-girls', ['user_id' => $girl->id, 'dates' => [$date], 'reason' => 'Chosen by the LUVZY team.'])->assertRedirect();
        $booking = SpotlightBooking::query()->firstOrFail();

        $this->patch('/admin/spotlight/bookings/'.$booking->id.'/cancel', ['reason' => 'Team changed the schedule.'])->assertRedirect()->assertSessionHas('success');
        $this->patch('/admin/spotlight/bookings/'.$booking->id.'/cancel', ['reason' => 'Team changed the schedule.'])->assertRedirect();

        $this->assertDatabaseCount('wallet_ledger_entries', 0);
        $this->assertDatabaseCount('wallet_accounts', 0);
        $this->assertDatabaseHas('spotlight_bookings', ['id' => $booking->id, 'status' => 'cancelled', 'payment_status' => 'complimentary']);
        $this->assertDatabaseHas('spotlight_slots', ['spotlight_date' => $date, 'gender_category' => 'girl', 'status' => 'available', 'booking_id' => null]);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_girls_search_returns_only_eligible_girls_with_masked_phones(): void
    {
        $eligible = $this->member('girl', 'Meera Eligible');
        $eligible->forceFill(['phone_number' => '+919876543210'])->save();
        $this->member('girl', 'Meera Suspended')->forceFill(['status' => 'suspended'])->save();
        $this->member('girl', 'Meera Unverified')->forceFill(['is_verified' => false])->save();
        $this->member('boy', 'Meera Boy');
        $planless = $this->member('girl', 'Meera Planless');
        $planless->forceFill(['is_paid_host' => true, 'host_call_plan_id' => null])->save();
        $admin = $this->admin(['spotlight.view', 'spotlight.calendar.manage']);

        $response = $this->actingAsAdmin($admin)->getJson('/admin/spotlight/girls?search=Meera')->assertOk();
        $this->assertSame([$eligible->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertSame('Test City', $response->json('data.0.city'));
        $this->assertSame('••••••••3210', $response->json('data.0.phone'));
        $this->getJson('/admin/spotlight/girls?search=M')->assertOk()->assertJsonPath('data', []);
    }

    public function test_phone_search_needs_contact_permission_and_an_exact_full_number(): void
    {
        $girl = $this->member('girl', 'Anika Phone');
        $girl->forceFill(['phone_number' => '+919876543210'])->save();

        $this->actingAsAdmin($this->admin(['spotlight.view', 'spotlight.calendar.manage']));
        foreach (['9876543', '3210', '9876543210', '+919876543210'] as $term) {
            $this->getJson('/admin/spotlight/girls?search='.urlencode($term))->assertOk()->assertJsonPath('data', []);
        }
    }

    public function test_admin_with_contact_permission_finds_a_girl_by_exact_full_phone_only(): void
    {
        $girl = $this->member('girl', 'Anika Phone');
        $girl->forceFill(['phone_number' => '+919876543210'])->save();

        $this->actingAsAdmin($this->admin(['spotlight.view', 'spotlight.calendar.manage', 'users.contact.view']));
        foreach (['9876543210', '+919876543210', '919876543210'] as $term) {
            $this->getJson('/admin/spotlight/girls?search='.urlencode($term))->assertOk()->assertJsonPath('data.0.id', $girl->id);
        }
        foreach (['9876543', '3210', '987654321'] as $term) {
            $this->getJson('/admin/spotlight/girls?search='.urlencode($term))->assertOk()->assertJsonPath('data', []);
        }
    }

    public function test_a_complimentary_booking_whose_dates_have_all_passed_cannot_be_cancelled(): void
    {
        $girl = $this->member('girl');
        $admin = $this->admin(['spotlight.view', 'spotlight.cancel', 'spotlight.refund']);
        $date = now('UTC')->addDays(2)->toDateString();
        $booking = app(SpotlightBookingService::class)->featureGirl($girl, [$date], $admin);

        Carbon::setTestNow(Carbon::parse($date.' 12:00:00', 'UTC'));
        $this->actingAsAdmin($admin)->from('/admin/spotlight')->patch('/admin/spotlight/bookings/'.$booking->id.'/cancel', ['reason' => 'Cancel on the active day.'])->assertSessionHas('success');
        $this->assertDatabaseHas('spotlight_bookings', ['id' => $booking->id, 'status' => 'cancelled']);

        $other = app(SpotlightBookingService::class)->featureGirl($girl, [now('UTC')->addDay()->toDateString()], $admin);
        Carbon::setTestNow(Carbon::parse($date.' 12:00:00', 'UTC')->addDays(2));
        $this->patch('/admin/spotlight/bookings/'.$other->id.'/cancel', ['reason' => 'Too late to cancel this.'])->assertSessionHasErrors('booking');
        $this->assertDatabaseHas('spotlight_bookings', ['id' => $other->id, 'status' => 'confirmed']);
        Carbon::setTestNow();
    }

    private function member(string $gender, string $name = 'Member'): User
    {
        $user = User::factory()->acceptedHostTermsIf($gender === 'girl')->create(['name' => $name, 'status' => 'active', 'is_verified' => true]);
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
        $admin = AdminUser::query()->create(['name' => 'Spotlight operator', 'email' => 'spotlight-featured@example.test', 'password' => Hash::make('secret-password'), 'is_active' => true]);
        $role = AdminRole::query()->create(['name' => 'Spotlight operations', 'slug' => 'spotlight-operations', 'is_system' => false]);
        $role->permissions()->attach(collect($permissions)->map(fn (string $slug) => AdminPermission::query()->create(['name' => $slug, 'slug' => $slug, 'module' => 'spotlight'])->getKey()));
        $admin->roles()->attach($role->getKey());

        return $admin;
    }
}
