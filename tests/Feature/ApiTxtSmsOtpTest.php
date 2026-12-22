<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebsiteLoginOtpChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** APITxT SMS OTP delivery: Laravel still generates and verifies the code, APITxT only delivers it. */
final class ApiTxtSmsOtpTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543210';

    private const AUTH_KEY = 'fake-apitxt-key-k3y';

    private const URL = 'https://apitxt.com/api/sendOTP';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ]);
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

    /** @return array<string, array{string}> */
    public static function clients(): array
    {
        return ['app' => ['app'], 'website' => ['website']];
    }

    /** @return array<string, array{int, mixed}> */
    public static function providerFailures(): array
    {
        return [
            'http 200 error status' => [200, ['status' => 'error', 'message' => 'Missing mobile']],
            'http 401 auth failed' => [401, ['status' => 'AUTH_FAILED', 'message' => 'Invalid Auth Key']],
            'http 400 invalid receiver' => [400, ['status' => 'error', 'message' => 'Invalid receiver 12345', 'code' => 400]],
            'http 500' => [500, ['status' => 'error']],
            'invalid json' => [200, 'this is not json'],
            'unknown status' => [200, ['status' => 'queued-for-review']],
        ];
    }

    #[DataProvider('clients')]
    public function test_enabled_flag_sends_one_form_post_and_the_code_verifies_in_laravel(string $client): void
    {
        Http::preventStrayRequests();
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'success'])]);

        $challengeId = $this->requestOtp($client, self::PHONE)->assertAccepted()->assertJsonStructure(['challenge_id', 'message'])->json('challenge_id');

        Http::assertSentCount(1);
        Http::assertSent(static function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === self::URL
                && $request->isForm()
                && $request['authkey'] === self::AUTH_KEY
                && $request['mobile'] === '9876543210'
                && $request['channel'] === 'sms'
                && $request['country'] === '91'
                && preg_match('/^\d{6}$/', (string) $request['otp']) === 1
                && $request['otp'] !== '123456'
                && ! array_key_exists('template_id', $request->data());
        });

        // LUVZY_DEMO_OTP is still true here: APITxT must override the demo code.
        $this->postJson("/api/v1/{$client}/auth/otp/verify", ['phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => '123456'])
            ->assertUnprocessable()->assertJsonValidationErrors(['otp']);
        $this->postJson("/api/v1/{$client}/auth/otp/verify", ['phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => $this->sentCode()])
            ->assertAccepted()->assertJsonPath('registration_required', true);
    }

    public function test_template_id_is_sent_only_when_set(): void
    {
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'ok'])]);
        config(['services.apitxt.template_id' => 'TPL-123']);

        $this->requestOtp('website', self::PHONE)->assertAccepted();

        Http::assertSent(static fn (Request $request): bool => $request['template_id'] === 'TPL-123');
    }

    #[DataProvider('clients')]
    public function test_flag_off_never_calls_apitxt_and_the_demo_code_still_works(string $client): void
    {
        config(['services.apitxt.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake();

        $challengeId = $this->requestOtp($client, self::PHONE)->assertAccepted()->json('challenge_id');
        $this->postJson("/api/v1/{$client}/auth/otp/verify", ['phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => '123456'])
            ->assertAccepted()->assertJsonPath('registration_required', true);

        Http::assertNothingSent();
    }

    #[DataProvider('providerFailures')]
    public function test_provider_failures_answer_503_and_leave_no_challenge(int $status, mixed $body): void
    {
        Http::fake(['apitxt.com/*' => Http::response($body, $status)]);

        foreach (['app', 'website'] as $client) {
            $this->requestOtp($client, self::PHONE)
                ->assertStatus(503)
                ->assertJsonPath('message', __('errors.auth.otp_delivery_failed'));
        }

        $this->assertDatabaseCount('website_login_otp_challenges', 0);
    }

    public function test_timeout_answers_503_and_leaves_no_challenge(): void
    {
        Http::fake(static function (): never {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->requestOtp('website', self::PHONE)->assertStatus(503)->assertJsonPath('message', __('errors.auth.otp_delivery_failed'));

        $this->assertDatabaseCount('website_login_otp_challenges', 0);
    }

    #[DataProvider('clients')]
    public function test_enabled_without_an_auth_key_is_unavailable_and_sends_nothing(string $client): void
    {
        config(['services.apitxt.auth_key' => '']);
        Http::preventStrayRequests();
        Http::fake();

        $this->requestOtp($client, self::PHONE)->assertStatus(503)->assertJsonPath('message', __('errors.auth.otp_unavailable'));

        Http::assertNothingSent();
        $this->assertDatabaseCount('website_login_otp_challenges', 0);
    }

    public function test_failure_log_contains_neither_the_code_the_key_nor_the_phone(): void
    {
        Log::spy();
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'error', 'message' => 'Bad key '.self::AUTH_KEY.' for 9876543210 and +919876543210 code 998877'], 400)]);

        $this->requestOtp('website', self::PHONE)->assertStatus(503);

        $captured = [];
        Log::shouldHaveReceived('warning')->withArgs(static function (string $message, array $context = []) use (&$captured): bool {
            if ($message === 'APITxT OTP delivery failed.') {
                $captured[] = $context;
            }

            return true;
        });
        $this->assertCount(1, $captured);
        $this->assertSame(400, $captured[0]['http_status']);
        $this->assertSame('error', $captured[0]['provider_status']);
        $logged = json_encode($captured, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::AUTH_KEY, $logged);
        $this->assertStringNotContainsString('9876543210', $logged);
        $this->assertStringNotContainsString('998877', $logged);
        $this->assertStringNotContainsString($this->sentCode(), $logged);
    }

    public function test_timeout_log_carries_only_the_exception_class(): void
    {
        Log::spy();
        Http::fake(static function (): never {
            throw new ConnectionException('timed out calling https://apitxt.com/?authkey='.self::AUTH_KEY);
        });

        $this->requestOtp('website', self::PHONE)->assertStatus(503);

        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => $message === 'APITxT OTP delivery failed.' && $context === ['reason' => 'ConnectionException'])->once();
    }

    public function test_connection_failure_log_adds_only_the_curl_error_number(): void
    {
        Log::spy();
        Http::fake(static function (): never {
            throw new ConnectionException('cURL error 28: Connection timed out after 10001 milliseconds for https://apitxt.com/?authkey='.self::AUTH_KEY);
        });

        $this->requestOtp('website', self::PHONE)->assertStatus(503);

        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => $message === 'APITxT OTP delivery failed.' && $context === ['reason' => 'ConnectionException', 'curl_error' => 28])->once();
    }

    #[DataProvider('clients')]
    public function test_phone_link_request_keeps_the_neutral_answer_when_delivery_fails(string $client): void
    {
        $user = User::factory()->create(['status' => 'active']);
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'error'], 200)]);

        $this->postJson("/api/v1/{$client}/auth/phone/link/request", ['email' => $user->email, 'password' => 'password', 'phone' => self::PHONE])
            ->assertAccepted()
            ->assertJsonStructure(['challenge_id', 'message']);

        Http::assertSentCount(1);
        $this->assertDatabaseCount('website_login_otp_challenges', 0);
    }

    public function test_requesting_twice_keeps_working_and_the_newer_code_verifies(): void
    {
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'success'])]);

        $this->requestOtp('website', self::PHONE)->assertAccepted();
        $second = $this->requestOtp('website', self::PHONE)->assertAccepted()->json('challenge_id');

        Http::assertSentCount(2);
        $this->assertSame(2, WebsiteLoginOtpChallenge::query()->count());
        $this->postJson('/api/v1/website/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $second, 'otp' => $this->sentCode()])
            ->assertAccepted()->assertJsonPath('registration_required', true);
    }

    #[DataProvider('clients')]
    public function test_mixed_case_success_status_is_accepted_and_no_authorization_header_is_sent(string $client): void
    {
        Http::fake(['apitxt.com/*' => Http::response(['status' => 'SuCcEsS'])]);

        $this->requestOtp($client, self::PHONE)->assertAccepted();

        Http::assertSent(static fn (Request $request): bool => ! $request->hasHeader('Authorization'));
    }

    public function test_http_200_json_list_body_is_a_failure(): void
    {
        Http::fake(['apitxt.com/*' => Http::response([['status' => 'success']], 200)]);

        $this->requestOtp('website', self::PHONE)->assertStatus(503);

        $this->assertDatabaseCount('website_login_otp_challenges', 0);
    }

    private function requestOtp(string $client, string $phone): TestResponse
    {
        return $this->postJson("/api/v1/{$client}/auth/otp/request", ['phone' => $phone]);
    }

    /** The code Laravel handed to the (faked) provider in the latest request. */
    private function sentCode(): string
    {
        $recorded = Http::recorded();
        $this->assertNotEmpty($recorded);

        return (string) $recorded->last()[0]['otp'];
    }
}
