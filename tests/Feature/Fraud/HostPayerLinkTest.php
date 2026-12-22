<?php

declare(strict_types=1);

namespace Tests\Feature\Fraud;

use App\Models\User;
use App\Models\UserRiskSignal;
use App\Services\Fraud\HostPayerLinkService;
use App\Services\Referrals\UserRiskSignalRecorder;
use App\Support\IpPrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

/** F2: device and sign-up network signals exist for hosts too, so a payer can be compared with the host. */
final class HostPayerLinkTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    private const PHONE = '+919811122233';

    private function registerDevice(User $user, string $fid): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken('app')->plainTextToken)->postJson('/api/mobile/v1/devices', ['fid' => $fid, 'platform' => 'android'])->assertOk();
    }

    private function links(): HostPayerLinkService
    {
        return app(HostPayerLinkService::class);
    }

    public function test_a_girl_and_a_boy_registering_the_same_device_are_linked_as_shared_device(): void
    {
        $girl = $this->girl('Host');
        $boy = $this->boy('Payer');
        $stranger = $this->boy('Stranger');
        $this->registerDevice($girl, 'fid_SHARED_DEVICE_1');
        $this->registerDevice($boy, 'fid_SHARED_DEVICE_1');
        $this->registerDevice($stranger, 'fid_OTHER_DEVICE_2');

        $links = $this->links()->linksFor($girl->id, [$boy->id, $stranger->id]);

        $this->assertSame(['shared_device'], $links[$boy->id]);
        $this->assertSame([], $links[$stranger->id]);
        $this->assertSame(1, UserRiskSignal::query()->where('user_id', $girl->id)->where('kind', UserRiskSignal::DEVICE)->count());
    }

    public function test_girl_signup_ip_is_recorded_as_a_hash_and_links_a_payer_on_the_same_network(): void
    {
        $challenge = $this->postJson('/api/v1/app/auth/otp/request', ['phone' => self::PHONE])->assertAccepted()->json('challenge_id');
        $handoff = $this->postJson('/api/v1/app/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challenge, 'otp' => '123456'])->assertAccepted()->json();
        $this->postJson('/api/v1/app/auth/register', [
            'phone' => self::PHONE, 'challenge_id' => $challenge, 'registration_token' => $handoff['registration_token'],
            'name' => 'New Host', 'city' => 'Pune', 'account_type' => 'girl', 'adult_consent' => true, 'date_of_birth' => '1995-01-01',
        ], ['REMOTE_ADDR' => '203.0.113.9'])->assertCreated();

        $girl = User::query()->where('phone_number', self::PHONE)->firstOrFail();
        $row = UserRiskSignal::query()->where('user_id', $girl->id)->where('kind', UserRiskSignal::SIGNUP_IP)->sole();
        $this->assertSame(UserRiskSignalRecorder::fingerprint(UserRiskSignal::SIGNUP_IP, '203.0.113.9'), $row->value_hmac);
        $this->assertSame(64, strlen($row->value_hmac));
        $stored = json_encode(DB::table('user_risk_signals')->get()->all(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('203.0.113', $stored);
        $this->assertStringNotContainsString((string) IpPrefix::of('203.0.113.9'), $stored);

        $boy = $this->boy('Payer on the same network');
        app(UserRiskSignalRecorder::class)->record($boy->id, UserRiskSignal::SIGNUP_IP, '203.0.113.77');

        $this->assertSame(['shared_signup_ip'], $this->links()->linksFor($girl->id, [$boy->id])[$boy->id]);
    }

    public function test_a_payer_contact_equal_to_the_host_phone_is_flagged_and_only_kinds_are_returned(): void
    {
        $girl = $this->girl('Host');
        $boy = $this->boy('Payer');
        app(UserRiskSignalRecorder::class)->record($boy->id, UserRiskSignal::PAY_CONTACT, preg_replace('/^\+91/', '0', (string) $girl->phone_number));

        $links = $this->links()->linksFor($girl->id, [$boy->id, $girl->id, 0]);

        $this->assertSame([$boy->id => ['payer_contact_is_host_phone']], $links);
        $this->assertStringNotContainsString((string) $girl->phone_number, json_encode($links, JSON_THROW_ON_ERROR));
    }

    public function test_no_payers_means_no_links(): void
    {
        $this->assertSame([], $this->links()->linksFor($this->girl()->id, []));
    }
}
