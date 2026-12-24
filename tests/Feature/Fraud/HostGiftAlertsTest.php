<?php

declare(strict_types=1);

namespace Tests\Feature\Fraud;

use App\Models\CallGift;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Services\Payments\PaymentAnomalyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

/** F5: alerts only. Each rule fires once above its threshold, never below it, and is deduplicated per host and window. */
final class HostGiftAlertsTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
        config(['fraud.host_gift_alerts' => [
            'pair_coins_24h' => ['enabled' => true, 'threshold' => 1000, 'window_minutes' => 1440],
            'host_single_payer_share_7d' => ['enabled' => true, 'min_total_coins' => 1000, 'share_percent' => 80, 'window_minutes' => 10080],
            'new_payer_to_host' => ['enabled' => true, 'threshold' => 500, 'account_age_days' => 7, 'window_minutes' => 1440],
            'host_earnings_spike' => ['enabled' => true, 'min_paise' => 10000, 'multiplier' => 5, 'window_minutes' => 1440],
            'host_short_paid_calls_24h' => ['enabled' => true, 'threshold' => 3, 'max_seconds' => 10, 'window_minutes' => 1440],
        ]]);
    }

    /** An answered, billable call that lasted $seconds. */
    private function shortCall(User $caller, User $host, int $seconds, bool $billable = true, ?Carbon $at = null): void
    {
        $at ??= now()->subHour();
        $this->callSession($caller, $host, [
            'created_at' => $at, 'is_billable' => $billable, 'answered_at' => $at->copy()->addSeconds(2), 'ended_at' => $at->copy()->addSeconds(2 + $seconds),
        ]);
    }

    private function gift(User $sender, User $host, int $coins, int $paise = 0, ?Carbon $at = null): void
    {
        $call = $this->callSession($sender, $host);
        CallGift::query()->forceCreate([
            'call_session_id' => $call->id, 'sender_user_id' => $sender->id, 'recipient_user_id' => $host->id, 'coins' => $coins,
            'host_paise' => $paise, 'idempotency_key' => 'alert-gift-'.(++$this->sequence), 'created_at' => $at ?? now(),
        ]);
    }

    /** An old account, so only the rule under test can fire. @return array{0: User, 1: User} */
    private function pair(): array
    {
        $boy = $this->boy('Payer');
        $boy->forceFill(['created_at' => now()->subYear()])->save();

        return [$boy, $this->girl('Host')];
    }

    private function alerts(string $rule, User $host): int
    {
        return PaymentAlert::query()->where('rule', $rule)->where('user_id', $host->id)->count();
    }

    private function detect(): array
    {
        return app(PaymentAnomalyService::class)->detect();
    }

    public function test_pair_coins_fires_once_at_the_threshold_and_not_below_it(): void
    {
        [$boy, $host] = $this->pair();
        $this->gift($boy, $host, 999);
        $this->detect();
        $this->assertSame(0, $this->alerts('pair_coins_24h', $host));

        $this->gift($boy, $host, 1);
        $this->detect();
        $this->detect();
        $this->assertSame(1, $this->alerts('pair_coins_24h', $host));
        $this->assertSame(1000, (int) PaymentAlert::query()->where('rule', 'pair_coins_24h')->value('count'));
    }

    public function test_pair_coins_ignores_gifts_older_than_24_hours(): void
    {
        [$boy, $host] = $this->pair();
        $this->gift($boy, $host, 2000, 0, now()->subHours(25));
        $this->detect();

        $this->assertSame(0, $this->alerts('pair_coins_24h', $host));
    }

    public function test_single_payer_share_needs_both_enough_total_and_a_dominant_payer(): void
    {
        [$boy, $host] = $this->pair();
        $other = $this->boy('Other');
        $other->forceFill(['created_at' => now()->subYear()])->save();
        // Total 1000 but the top payer sent 70 percent: below the share threshold.
        $this->gift($boy, $host, 700, 0, now()->subDays(3));
        $this->gift($other, $host, 300, 0, now()->subDays(3));
        $this->detect();
        $this->assertSame(0, $this->alerts('host_single_payer_share_7d', $host));

        // 800 of 1100 is 72 percent: still below. 1400 of 1700 is 82 percent: fires, once.
        $this->gift($boy, $host, 100, 0, now()->subDays(2));
        $this->detect();
        $this->assertSame(0, $this->alerts('host_single_payer_share_7d', $host));
        $this->gift($boy, $host, 600, 0, now()->subDay());
        $this->detect();
        $this->detect();
        $this->assertSame(1, $this->alerts('host_single_payer_share_7d', $host));
        $this->assertSame(82, (int) PaymentAlert::query()->where('rule', 'host_single_payer_share_7d')->value('count'));
    }

    public function test_single_payer_share_does_not_fire_for_a_small_total(): void
    {
        [$boy, $host] = $this->pair();
        $this->gift($boy, $host, 900, 0, now()->subDays(2));
        $this->detect();

        $this->assertSame(0, $this->alerts('host_single_payer_share_7d', $host));
    }

    public function test_a_new_payer_account_fires_only_for_a_first_time_pair_above_the_threshold(): void
    {
        $host = $this->girl('Host');
        $young = $this->boy('Young');
        $old = $this->boy('Old');
        $old->forceFill(['created_at' => now()->subMonths(2)])->save();

        $this->gift($old, $host, 600);
        $this->gift($young, $host, 499);
        $this->detect();
        $this->assertSame(0, $this->alerts('new_payer_to_host', $host));

        $this->gift($young, $host, 1);
        $this->detect();
        $this->detect();
        $this->assertSame(1, $this->alerts('new_payer_to_host', $host));
    }

    public function test_a_new_payer_who_already_gifted_this_host_before_the_window_is_not_new_to_her(): void
    {
        $host = $this->girl('Host');
        $young = $this->boy('Young');
        $this->gift($young, $host, 10, 0, now()->subDays(3));
        $this->gift($young, $host, 800);
        $this->detect();

        $this->assertSame(0, $this->alerts('new_payer_to_host', $host));
    }

    public function test_earnings_spike_needs_the_minimum_and_a_multiple_of_the_previous_daily_average(): void
    {
        [$boy, $host] = $this->pair();
        // Previous 7 days: 7000 paise (daily average 1000).
        $this->gift($boy, $host, 10, 7000, now()->subDays(4));
        $this->gift($boy, $host, 10, 9999);
        $this->detect();
        $this->assertSame(0, $this->alerts('host_earnings_spike', $host));

        $this->gift($boy, $host, 10, 1);
        $this->detect();
        $this->detect();
        $this->assertSame(1, $this->alerts('host_earnings_spike', $host));
        $this->assertSame(100, (int) PaymentAlert::query()->where('rule', 'host_earnings_spike')->value('count'));
    }

    public function test_earnings_spike_does_not_fire_when_the_host_always_earned_this_much(): void
    {
        [$boy, $host] = $this->pair();
        foreach (range(2, 6) as $day) {
            $this->gift($boy, $host, 10, 20000, now()->subDays($day));
        }
        $this->gift($boy, $host, 10, 20000);
        $this->detect();

        $this->assertSame(0, $this->alerts('host_earnings_spike', $host));
    }

    public function test_alerts_are_only_alerts_and_a_disabled_rule_stays_silent(): void
    {
        [$boy, $host] = $this->pair();
        config(['fraud.host_gift_alerts.pair_coins_24h.enabled' => false]);
        $this->gift($boy, $host, 5000);
        $this->detect();

        $this->assertSame(0, $this->alerts('pair_coins_24h', $host));
        $this->assertSame('active', $host->fresh()->status);
        $this->assertSame(1, CallGift::query()->count());
    }

    public function test_a_resolved_alert_is_not_raised_again_inside_its_window_unless_it_gets_worse(): void
    {
        [$boy, $host] = $this->pair();
        $this->gift($boy, $host, 1000);
        $this->detect();
        $alert = PaymentAlert::query()->where('rule', 'pair_coins_24h')->where('user_id', $host->id)->firstOrFail();
        $alert->forceFill(['status' => PaymentAlert::RESOLVED])->save();

        $this->detect();
        $this->assertSame(1, $this->alerts('pair_coins_24h', $host));

        $this->gift($boy, $host, 500);
        $this->detect();
        $this->assertSame(2, $this->alerts('pair_coins_24h', $host));
    }

    public function test_an_open_alert_is_refreshed_not_duplicated_on_every_scan_for_all_rules(): void
    {
        [$boy, $host] = $this->pair();
        $this->gift($boy, $host, 1000, 20000);
        $this->detect();
        $this->detect();
        $this->detect();

        foreach (['pair_coins_24h', 'host_single_payer_share_7d', 'host_earnings_spike'] as $rule) {
            $this->assertSame(1, $this->alerts($rule, $host), $rule);
        }
    }

    public function test_short_paid_calls_fire_once_for_a_host_at_the_threshold_and_not_below_it(): void
    {
        [$boy, $host] = $this->pair();
        $this->shortCall($boy, $host, 10);
        $this->shortCall($boy, $host, 4);
        $this->detect();
        $this->assertSame(0, $this->alerts('host_short_paid_calls_24h', $host));

        $this->shortCall($boy, $host, 1);
        $this->detect();
        $this->detect();

        $this->assertSame(1, $this->alerts('host_short_paid_calls_24h', $host));
        $alert = PaymentAlert::query()->where('rule', 'host_short_paid_calls_24h')->where('user_id', $host->id)->sole();
        $this->assertSame(3, $alert->count);
        $this->assertSame(1440, $alert->window_minutes);
    }

    public function test_short_paid_calls_ignore_long_unanswered_unbillable_and_old_calls(): void
    {
        [$boy, $host] = $this->pair();
        $this->shortCall($boy, $host, 3);
        $this->shortCall($boy, $host, 3);
        $this->shortCall($boy, $host, 11); // longer than 10 s
        $this->shortCall($boy, $host, 3, false); // free call
        $this->shortCall($boy, $host, 3, true, now()->subDays(2)); // outside 24 hours
        $this->callSession($boy, $host, ['answered_at' => null, 'ended_at' => null, 'status' => 'missed']); // never answered
        $this->detect();
        $this->assertSame(0, $this->alerts('host_short_paid_calls_24h', $host));

        $this->shortCall($boy, $host, 3);
        $this->detect();
        $this->assertSame(1, $this->alerts('host_short_paid_calls_24h', $host));
    }

    public function test_short_paid_calls_are_counted_per_host_and_can_be_disabled(): void
    {
        [$boy, $host] = $this->pair();
        $other = $this->girl('Other host');
        foreach (range(1, 3) as $ignored) {
            $this->shortCall($boy, $host, 2);
        }
        $this->shortCall($boy, $other, 2);
        config(['fraud.host_gift_alerts.host_short_paid_calls_24h.enabled' => false]);
        $this->detect();
        $this->assertSame(0, $this->alerts('host_short_paid_calls_24h', $host));

        config(['fraud.host_gift_alerts.host_short_paid_calls_24h.enabled' => true]);
        $this->detect();
        $this->assertSame(1, $this->alerts('host_short_paid_calls_24h', $host));
        $this->assertSame(0, $this->alerts('host_short_paid_calls_24h', $other));
    }

    public function test_shipped_defaults_are_monitoring_thresholds_above_ordinary_heavy_use(): void
    {
        $defaults = require base_path('config/fraud.php');
        $rules = $defaults['host_gift_alerts'];

        $this->assertSame(10000, $rules['pair_coins_24h']['threshold']);
        $this->assertSame(5000, $rules['host_single_payer_share_7d']['min_total_coins']);
        $this->assertSame(80, $rules['host_single_payer_share_7d']['share_percent']);
        $this->assertSame(95, $rules['host_single_payer_share_7d']['top_two_share_percent']);
        $this->assertSame(1500, $rules['new_payer_to_host']['threshold']);
        $this->assertSame(500000, $rules['host_earnings_spike']['min_paise']);
        $this->assertSame(5, $rules['host_earnings_spike']['multiplier']);
        $this->assertTrue($rules['host_short_paid_calls_24h']['enabled']);
        $this->assertSame(10, $rules['host_short_paid_calls_24h']['threshold']);
        $this->assertSame(10, $rules['host_short_paid_calls_24h']['max_seconds']);
        $this->assertSame(1440, $rules['host_short_paid_calls_24h']['window_minutes']);
    }
}
