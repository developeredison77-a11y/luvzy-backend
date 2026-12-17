<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SmsSendLog;
use App\Models\WebsiteLoginOtpChallenge;
use App\Services\Auth\SmsSendReceipt;
use App\Services\Sms\SmsSendLogRecorder;
use App\Support\Auth\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Every OTP SMS attempt leaves one sms_send_logs row, without ever changing how the send behaves. */
final class SmsSendLogTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543210';

    private const AUTH_KEY = 'fake-apitxt-key-k3y';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        config([
            'services.apitxt.enabled' => true,
            'services.apitxt.auth_key' => self::AUTH_KEY,
            'services.apitxt.base_url' => 'https://apitxt.com',
            'services.apitxt.otp_endpoint' => '/api/sendOTP',
            'services.apitxt.channel' => 'sms',
            'services.apitxt.template_id' => null,
            'services.apitxt.country' => '91',
        ]);
    }

    public function test_a_send_with_data_stores_the_request_id_and_cost(): void
    {
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'success', 'message' => 'Sms OTP Sent Successfully', 'data' => ['request_id' => 'SMS-OTP-A1B2C3D4', 'mobile' => '919876543210', 'cost' => 0.25]])]);

        $this->requestOtp('website')->assertAccepted();

        $row = SmsSendLog::query()->sole();
        $this->assertSame('apitxt', $row->provider);
        $this->assertSame('website_login', $row->purpose);
        $this->assertSame('sent', $row->status);
        $this->assertSame('SMS-OTP-A1B2C3D4', $row->request_id);
        $this->assertSame(0.25, $row->cost);
        $this->assertSame('pending', $row->delivery_status);
        $this->assertSame('3210', $row->phone_last4);
        $this->assertSame(PhoneNumber::fingerprint(self::PHONE), $row->getRawOriginal('phone_hash'));
        $this->assertSame(200, $row->http_status);
        $this->assertSame('success', $row->provider_status);
    }

    public function test_a_bare_success_body_stores_nulls(): void
    {
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'success'])]);

        $this->requestOtp('app')->assertAccepted();

        $row = SmsSendLog::query()->sole();
        $this->assertSame('app_login', $row->purpose);
        $this->assertNull($row->request_id);
        $this->assertNull($row->cost);
        $this->assertSame('sent', $row->status);
    }

    public function test_hostile_receipt_fields_are_dropped_and_the_send_still_succeeds(): void
    {
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'success', 'data' => ['request_id' => str_repeat('x', 101), 'cost' => 99999]])]);
        $this->requestOtp('website')->assertAccepted();
        $row = SmsSendLog::query()->sole();
        $this->assertNull($row->request_id);
        $this->assertNull($row->cost);

        Http::fake(['apitxt.com/*' => Http::response(['status' => 'success', 'data' => 'not-an-object'])]);
        $this->requestOtp('website', '+919876543211')->assertAccepted();
        $this->assertSame(2, SmsSendLog::query()->count());
    }

    public function test_a_failed_send_is_logged_with_a_sanitised_message_and_the_response_is_unchanged(): void
    {
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'error', 'message' => 'Invalid receiver 9876543210 key '.self::AUTH_KEY], 400)]);

        $this->requestOtp('website')->assertStatus(503);

        $this->assertSame(0, WebsiteLoginOtpChallenge::query()->count());
        $row = SmsSendLog::query()->sole();
        $this->assertSame('failed', $row->status);
        $this->assertSame(400, $row->http_status);
        $this->assertSame('error', $row->provider_status);
        $this->assertNull($row->request_id);
        $this->assertNull($row->delivery_status);
        $this->assertStringNotContainsString('9876543210', (string) $row->provider_message);
        $this->assertStringNotContainsString(self::AUTH_KEY, (string) $row->provider_message);
    }

    public function test_a_timeout_is_logged_as_failed(): void
    {
        Http::fake(static fn () => throw new ConnectionException('timeout'));

        $this->requestOtp('website')->assertStatus(503);

        $row = SmsSendLog::query()->sole();
        $this->assertSame('failed', $row->status);
        $this->assertSame('apitxt', $row->provider);
        $this->assertNull($row->http_status);
    }

    public function test_no_column_holds_the_otp_the_phone_or_the_key(): void
    {
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'success', 'message' => 'Sent to 9876543210', 'data' => ['request_id' => 'SMS-OTP-1', 'mobile' => '919876543210', 'cost' => 0.2]])]);
        $this->requestOtp('website')->assertAccepted();
        $code = (string) Http::recorded()->last()[0]['otp'];

        $attributes = SmsSendLog::query()->sole()->getAttributes();
        unset($attributes['phone_hash'], $attributes['created_at'], $attributes['updated_at']);
        $dump = json_encode($attributes, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($code, json_encode(array_filter($attributes, is_string(...)), JSON_THROW_ON_ERROR));
        foreach (['9876543210', '919876543210', self::AUTH_KEY] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
        $this->assertSame(64, strlen((string) SmsSendLog::query()->sole()->getRawOriginal('phone_hash')));
    }

    public function test_demo_mode_writes_no_row(): void
    {
        config(['services.apitxt.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake();

        $this->requestOtp('website')->assertAccepted();

        $this->assertSame(0, SmsSendLog::query()->count());
    }

    public function test_the_failure_fallback_names_the_bound_sender_when_there_is_no_receipt(): void
    {
        config(['services.apitxt.enabled' => false]);
        app(SmsSendLogRecorder::class)->recordFailed(null, self::PHONE, 'website_login');
        app(SmsSendLogRecorder::class)->recordSent(SmsSendReceipt::none('twilio'), self::PHONE, 'website_login');

        $this->assertSame(['twilio', 'twilio'], SmsSendLog::query()->orderBy('id')->pluck('provider')->all());
        $this->assertNull(SmsSendLog::query()->where('status', 'sent')->sole()->cost);
    }

    public function test_a_missing_log_table_does_not_change_otp_request_or_verify(): void
    {
        Schema::drop('sms_send_logs');
        Http::preventStrayRequests();
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'success', 'data' => ['request_id' => 'SMS-OTP-9', 'cost' => 0.25]])]);

        $challengeId = $this->requestOtp('website')->assertAccepted()->assertJsonStructure(['challenge_id', 'message'])->json('challenge_id');
        $code = (string) Http::recorded()->last()[0]['otp'];

        $this->postJson('/api/v1/website/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => $code])
            ->assertAccepted()->assertJsonPath('registration_required', true);
    }

    public function test_a_missing_log_table_does_not_change_the_failure_response(): void
    {
        Schema::drop('sms_send_logs');
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'error'], 500)]);

        $this->requestOtp('website')->assertStatus(503);
        $this->assertSame(0, WebsiteLoginOtpChallenge::query()->count());
    }

    private function requestOtp(string $client, string $phone = self::PHONE): TestResponse
    {
        return $this->postJson("/api/v1/{$client}/auth/otp/request", ['phone' => $phone]);
    }
}
