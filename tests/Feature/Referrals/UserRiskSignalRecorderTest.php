<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\User;
use App\Models\UserRiskSignal;
use App\Services\Referrals\UserRiskSignalRecorder;
use App\Support\IpPrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

final class UserRiskSignalRecorderTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    private function recorder(): UserRiskSignalRecorder
    {
        return app(UserRiskSignalRecorder::class);
    }

    public function test_it_stores_a_keyed_hash_and_never_the_raw_value(): void
    {
        $user = User::factory()->create();

        $this->recorder()->record($user->id, UserRiskSignal::DEVICE, 'fid-abc-123');

        $row = UserRiskSignal::query()->sole();
        $this->assertSame(hash_hmac('sha256', 'device|fid-abc-123', config('referrals.signal_key')), $row->value_hmac);
        $this->assertSame(64, strlen($row->value_hmac));
        $this->assertStringNotContainsString('fid-abc-123', json_encode(DB::table('user_risk_signals')->get()->all(), JSON_THROW_ON_ERROR));
    }

    public function test_the_key_changes_the_hash(): void
    {
        $first = UserRiskSignalRecorder::fingerprint('device', 'x');
        config(['referrals.signal_key' => 'another-key']);

        $this->assertNotSame($first, UserRiskSignalRecorder::fingerprint('device', 'x'));
    }

    public function test_the_same_value_of_another_kind_hashes_differently(): void
    {
        $this->assertNotSame(UserRiskSignalRecorder::fingerprint('pay_vpa', 'a@upi'), UserRiskSignalRecorder::fingerprint('pay_email', 'a@upi'));
    }

    public function test_recording_twice_keeps_one_row_and_refreshes_last_seen(): void
    {
        $user = User::factory()->create();
        [$one, $two] = [$this->paid($user, 1000), $this->paid($user, 1000)];
        $this->recorder()->record($user->id, UserRiskSignal::PAY_VPA, 'Asha@UPI', $one->id);
        $first = UserRiskSignal::query()->sole();

        $this->travel(2)->hours();
        $this->recorder()->record($user->id, UserRiskSignal::PAY_VPA, 'asha@upi', $two->id);

        $second = UserRiskSignal::query()->sole();
        $this->assertTrue($second->last_seen_at->greaterThan($first->last_seen_at));
        $this->assertEquals($first->first_seen_at, $second->first_seen_at);
        // The purchase that first showed the value stays.
        $this->assertSame($one->id, (int) $second->coin_purchase_id);
    }

    public function test_values_are_normalised_per_kind(): void
    {
        $fingerprint = UserRiskSignalRecorder::fingerprint(...);

        $this->assertSame($fingerprint('pay_contact', '+91 98765 43210'), $fingerprint('pay_contact', '9876543210'));
        $this->assertSame($fingerprint('pay_contact', '+919876543210'), $fingerprint('pay_contact', '09876543210'));
        $this->assertNotSame($fingerprint('pay_contact', '+919876543210'), $fingerprint('pay_contact', '+919876543211'));
        $this->assertSame($fingerprint('pay_email', 'Asha@Example.COM '), $fingerprint('pay_email', 'asha@example.com'));
        $this->assertSame($fingerprint('pay_vpa', 'ASHA@okbank'), $fingerprint('pay_vpa', 'asha@okbank'));
        $this->assertSame($fingerprint('signup_ip', '203.0.113.7'), $fingerprint('signup_ip', '203.0.113.250'));
        $this->assertNotSame($fingerprint('signup_ip', '203.0.113.7'), $fingerprint('signup_ip', '203.0.114.7'));
    }

    public function test_empty_or_invalid_values_record_nothing(): void
    {
        $user = User::factory()->create();

        foreach ([['device', ''], ['device', '   '], ['signup_ip', 'not-an-ip'], ['pay_contact', 'abc'], ['unknown_kind', 'x']] as [$kind, $raw]) {
            $this->recorder()->record($user->id, $kind, $raw);
        }
        $this->recorder()->record(0, 'device', 'x');

        $this->assertSame(0, UserRiskSignal::query()->count());
    }

    public function test_the_rows_per_member_are_bounded_and_the_oldest_go_first(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->recorder()->record($other->id, UserRiskSignal::DEVICE, 'other-device');

        foreach (range(1, 16) as $i) {
            $this->travel(1)->minutes();
            $this->recorder()->record($user->id, UserRiskSignal::DEVICE, "device-{$i}");
        }
        foreach (range(1, 23) as $i) {
            $this->travel(1)->minutes();
            $this->recorder()->record($user->id, UserRiskSignal::PAY_VPA, "vpa-{$i}@upi");
        }

        // Round 3 (B7): the 10 newest device rows plus the 3 first-seen rows are kept.
        $this->assertSame(13, UserRiskSignal::query()->where('user_id', $user->id)->where('kind', UserRiskSignal::DEVICE)->count());
        $this->assertSame(20, UserRiskSignal::query()->where('user_id', $user->id)->where('kind', UserRiskSignal::PAY_VPA)->count());
        $this->assertSame(1, UserRiskSignal::query()->where('user_id', $other->id)->count());
        $kept = UserRiskSignal::query()->where('user_id', $user->id)->where('kind', UserRiskSignal::DEVICE)->pluck('value_hmac')->all();
        $this->assertContains(UserRiskSignalRecorder::fingerprint(UserRiskSignal::DEVICE, 'device-16'), $kept);
        $this->assertContains(UserRiskSignalRecorder::fingerprint(UserRiskSignal::DEVICE, 'device-1'), $kept);
        $this->assertNotContains(UserRiskSignalRecorder::fingerprint(UserRiskSignal::DEVICE, 'device-4'), $kept);
    }

    public function test_it_never_throws(): void
    {
        Schema::drop('user_risk_signals');

        $this->recorder()->record(1, UserRiskSignal::DEVICE, 'x');

        $this->addToAssertionCount(1);
    }

    public function test_ip_prefix(): void
    {
        $this->assertSame('203.0.113.0/24', IpPrefix::of('203.0.113.77'));
        $this->assertSame('203.0.113.0/24', IpPrefix::of('::ffff:203.0.113.77'));
        $this->assertSame('2001:db8:1:2::/64', IpPrefix::of('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
        $this->assertSame(IpPrefix::of('2001:db8:1:2::1'), IpPrefix::of('2001:db8:1:2:ffff::9'));
        $this->assertNull(IpPrefix::of(null));
        $this->assertNull(IpPrefix::of(''));
        $this->assertNull(IpPrefix::of('999.1.1.1'));
    }
}
