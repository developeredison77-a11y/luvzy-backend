<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SpotlightBooking;
use App\Services\Spotlight\SpotlightBookingService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\Feature\Concerns\FinancialMySqlLedger;
use Tests\TestCase;

/**
 * Featured Spotlight races on a real MySQL database (separate PHP processes). Run only against an explicitly provisioned,
 * migrated, synthetic local MySQL database (see FinancialMySqlHarness). Spotlight slots are unique per (date, category) and
 * the database is never reset, so every test picks a date whose boy slot is free and releases it again in tearDown.
 */
final class FinancialMySqlSpotlightRaceTest extends TestCase
{
    use FinancialMySqlHarness;
    use FinancialMySqlLedger;

    /** @var list<string> */
    private array $usedDates = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinancialMySqlHarness();
    }

    protected function tearDown(): void
    {
        foreach ($this->usedDates as $date) {
            DB::table('spotlight_slots')->where('spotlight_date', $date)->where('gender_category', 'boy')
                ->update(['status' => 'available', 'booking_id' => null, 'updated_at' => now()]);
        }
        $this->usedDates = [];
        parent::tearDown();
    }

    public function test_two_boys_booking_the_same_date_get_one_booking(): void
    {
        $date = $this->freeDate();
        $price = $this->price($date);
        $first = $this->boy($price + 50);
        $second = $this->boy($price + 50);

        $results = $this->race([
            ['spotlight-book', ['buyer_id' => $first->id, 'date' => $date, 'key' => $this->key()]],
            ['spotlight-book', ['buyer_id' => $second->id, 'date' => $date, 'key' => $this->key()]],
        ]);

        $this->assertSame(1, count(array_keys($results, 'ok', true)), json_encode($results));
        $this->assertSame(1, count(array_keys($results, 'validation:dates', true)), json_encode($results));
        $winner = $results[0] === 'ok' ? $first : $second;
        $loser = $results[0] === 'ok' ? $second : $first;
        $this->assertSame(1, SpotlightBooking::query()->whereIn('user_id', [$first->id, $second->id])->count());
        $booking = SpotlightBooking::query()->where('user_id', $winner->id)->sole();
        $this->assertSame($price, (int) $booking->coins_charged);
        $slot = DB::table('spotlight_slots')->where('spotlight_date', $date)->where('gender_category', 'boy')->get();
        $this->assertCount(1, $slot);
        $this->assertSame('reserved', $slot[0]->status);
        $this->assertSame((int) $booking->id, (int) $slot[0]->booking_id);
        $this->assertSame(1, DB::table('spotlight_booking_dates')->where('booking_id', $booking->id)->count());
        $this->assertSame(50, $this->balanceOf($winner));
        $this->assertSame(1, $this->ledgerCount($winner, ['direction' => 'debit']));
        $this->assertSame($price, $this->ledgerSum($winner, ['direction' => 'debit']));
        $this->assertSame($price + 50, $this->balanceOf($loser));
        $this->assertSame(0, $this->ledgerCount($loser, ['direction' => 'debit']));
        $this->assertConserved($winner, $price + 50);
        $this->assertConserved($loser, $price + 50);
    }

    public function test_the_same_user_and_key_twice_books_and_debits_once(): void
    {
        $date = $this->freeDate();
        $price = $this->price($date);
        $boy = $this->boy($price * 2);
        $key = $this->key();

        $results = $this->race([
            ['spotlight-book', ['buyer_id' => $boy->id, 'date' => $date, 'key' => $key]],
            ['spotlight-book', ['buyer_id' => $boy->id, 'date' => $date, 'key' => $key]],
        ]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertSame(1, SpotlightBooking::query()->where('user_id', $boy->id)->count());
        $booking = SpotlightBooking::query()->where('user_id', $boy->id)->sole();
        $this->assertSame(1, $this->ledgerCount($boy, ['reference_type' => 'spotlight_booking']));
        $this->assertSame(1, $this->ledgerCount($boy, ['idempotency_key' => $booking->debit_ledger_key]));
        $this->assertSame($price, $this->ledgerSum($boy, ['direction' => 'debit']));
        $this->assertSame($price, $this->balanceOf($boy));
        $this->assertSame(1, DB::table('spotlight_booking_dates')->where('booking_id', $booking->id)->count());
        $this->assertSame(1, DB::table('spotlight_slots')->where('spotlight_date', $date)->where('gender_category', 'boy')->where('booking_id', $booking->id)->count());
        $this->assertConserved($boy, $price * 2);
    }

    /** Minute 2 (40 coins) is due and the balance after minute 1 equals the booking price exactly: only one of them can be paid. */
    public function test_booking_racing_a_call_minute_on_a_nearly_empty_wallet_never_goes_negative(): void
    {
        $date = $this->freeDate();
        $price = $this->price($date);
        $plan = $this->plan(videoRate: 40);
        $boy = $this->boy(40 + $price);
        $girl = $this->girl($plan->id);
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 70, chargedMinutes: 1);
        $this->assertSame($price, $this->balanceOf($boy));

        $results = $this->race([
            ['spotlight-book', ['buyer_id' => $boy->id, 'date' => $date, 'key' => $this->key()]],
            ['call-settle', ['call_id' => $call->id]],
        ]);

        $fresh = $call->fresh();
        $bookings = SpotlightBooking::query()->where('user_id', $boy->id)->count();
        if ($results[0] === 'ok') {
            // Booking first: it took every coin, so minute 2 was refused and the call ended.
            $this->assertSame('ok:ended:1', $results[1]);
            $this->assertSame('insufficient_balance', $fresh->end_reason);
            $this->assertSame(1, $bookings);
            $this->assertSame(0, $this->balanceOf($boy));
            $this->assertSame($price, $this->ledgerSum($boy, ['reference_type' => 'spotlight_booking']));
        } else {
            // Minute first: 40 coins were spent, so the booking could not be paid.
            $this->assertSame('validation:coins', $results[0]);
            $this->assertSame('ok:ongoing:2', $results[1]);
            $this->assertSame(0, $bookings);
            $this->assertSame($price - 40, $this->balanceOf($boy));
            $this->assertSame(0, DB::table('spotlight_slots')->where('spotlight_date', $date)->where('gender_category', 'boy')->where('status', 'reserved')->count());
        }
        $this->assertSame(1, $this->ledgerCount($boy, ['idempotency_key' => "call:{$call->id}:minute:1"]));
        $this->assertConserved($boy, 40 + $price);
    }

    public function test_two_admin_cancel_with_refund_calls_refund_once(): void
    {
        $date = $this->freeDate();
        $price = $this->price($date);
        $boy = $this->boy($price + 25);
        $booking = app(SpotlightBookingService::class)->book($boy, [$date], $this->key());
        $this->assertSame(25, $this->balanceOf($boy));
        $first = $this->admin('finance-manager');
        $second = $this->admin('finance-manager');

        $results = $this->race([
            ['spotlight-cancel', ['booking_id' => $booking->id, 'admin_id' => $first->id, 'reason' => 'Cancel A']],
            ['spotlight-cancel', ['booking_id' => $booking->id, 'admin_id' => $second->id, 'reason' => 'Cancel B']],
        ]);

        $this->assertSame(['ok', 'ok'], $results, 'The second cancel replays the first.');
        $fresh = $booking->fresh();
        $this->assertSame('cancelled', $fresh->status);
        $this->assertSame('refunded', $fresh->payment_status);
        $refundKey = 'spotlight:booking:'.$booking->id.':refund';
        $this->assertSame($refundKey, $fresh->refund_ledger_key);
        $this->assertSame(1, $this->ledgerCount($boy, ['idempotency_key' => $refundKey]));
        $this->assertSame(1, $this->ledgerCount($boy, ['reference_type' => 'spotlight_refund']));
        $this->assertSame($price, $this->ledgerSum($boy, ['reference_type' => 'spotlight_refund']));
        $this->assertSame($price + 25, $this->balanceOf($boy));
        $this->assertSame(1, DB::table('spotlight_admin_events')->where('booking_id', $booking->id)->where('event_type', 'cancel_refund')->count());
        $this->assertSame(0, DB::table('spotlight_slots')->where('booking_id', $booking->id)->count());
        $this->assertSame('available', DB::table('spotlight_slots')->where('spotlight_date', $date)->where('gender_category', 'boy')->value('status'));
        $this->assertConserved($boy, $price + 25);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------------

    /** A date (days 20-80 ahead, the range the existing Spotlight race test uses) whose boy slot is not taken. */
    private function freeDate(): string
    {
        $dates = range(20, 80);
        shuffle($dates);
        foreach ($dates as $days) {
            $candidate = now('UTC')->addDays($days)->toDateString();
            $taken = DB::table('spotlight_slots')->where('spotlight_date', $candidate)->where('gender_category', 'boy')->where('status', '!=', 'available')->exists();
            if (! $taken) {
                $this->usedDates[] = $candidate;

                return $candidate;
            }
        }
        $this->fail('The never-reset synthetic MySQL database needs a free Spotlight date.');
    }

    private function price(string $date): int
    {
        $service = app(SpotlightBookingService::class);

        return (int) $service->price([$date], $service->settings())[1];
    }

    private function key(): string
    {
        return 'fin-spot-'.bin2hex(random_bytes(8));
    }
}
