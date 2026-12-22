<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AccountAnalyticsSetting;
use App\Models\SmsSendLog;
use App\Services\Auth\SmsSendReceipt;
use App\Services\Sms\ApiTxtDeliveryReportProcessor;
use App\Services\Sms\SmsSendLogRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class ApiTxtDeliveryWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'tok_0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.apitxt.webhook_token' => self::TOKEN]);
        RateLimiter::clear('apitxt-webhook-invalid:127.0.0.1');
    }

    public function test_an_unset_or_short_configured_token_answers_404(): void
    {
        config(['services.apitxt.webhook_token' => null]);
        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Delivered')])->assertNotFound();

        config(['services.apitxt.webhook_token' => 'short-token']);
        $this->post($this->url('short-token'), ['data' => $this->payload('SMS-OTP-1', 'Delivered')])->assertNotFound();
    }

    public function test_a_wrong_or_short_url_token_answers_404_and_changes_nothing(): void
    {
        $row = $this->row('SMS-OTP-1');

        $this->post($this->url('tok_ffffffffffffffffffffffffffffffff'), ['data' => $this->payload('SMS-OTP-1', 'Delivered')])->assertNotFound();
        $this->post($this->url('tooshort'), ['data' => $this->payload('SMS-OTP-1', 'Delivered')])->assertNotFound();

        $this->assertSame('pending', $row->fresh()->delivery_status);
    }

    public function test_failed_token_attempts_are_rate_limited_per_ip(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->post($this->url('tok_ffffffffffffffffffffffffffffffff'), [])->assertNotFound();
        }

        $this->post($this->url('tok_ffffffffffffffffffffffffffffffff'), [])->assertStatus(429);
        // Even the right token waits for the window to pass.
        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Delivered')])->assertStatus(429);
    }

    public function test_a_form_data_field_updates_the_delivery_status(): void
    {
        $row = $this->row('SMS-OTP-1');

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Delivered', '2026-12-17 10:00:00')])
            ->assertOk()->assertExactJson(['status' => 'ok', 'updated' => 1, 'ignored' => 0]);

        $row = $row->fresh();
        $this->assertSame('delivered', $row->delivery_status);
        $this->assertSame('Delivered', $row->delivery_raw_status);
        // 10:00 IST is 04:30 UTC.
        $this->assertSame('2026-12-17 04:30:00', $row->delivery_reported_at?->format('Y-m-d H:i:s'));
        $this->assertNotNull($row->delivery_received_at);
        $this->assertNotNull(AccountAnalyticsSetting::query()->where('provider', 'apitxt')->first()?->state['webhook_last_received_at'] ?? null);
    }

    public function test_a_json_body_works_with_data_as_string_array_or_bare_list(): void
    {
        $a = $this->row('SMS-OTP-A');
        $b = $this->row('SMS-OTP-B');
        $c = $this->row('SMS-OTP-C');
        $items = static fn (string $id, string $status): array => [['requestId' => $id, 'report' => [['number' => '91XXXXXXXXXX', 'status' => $status, 'desc' => 'x', 'failedReason' => '', 'date' => '2026-12-17 10:00:00']]]];

        $this->postJson($this->url(self::TOKEN), ['data' => json_encode($items('SMS-OTP-A', 'Delivered'))])->assertOk()->assertJsonPath('updated', 1);
        $this->postJson($this->url(self::TOKEN), ['data' => $items('SMS-OTP-B', 'Failed')])->assertOk()->assertJsonPath('updated', 1);
        $this->postJson($this->url(self::TOKEN), $items('SMS-OTP-C', 'Delivered'))->assertOk()->assertJsonPath('updated', 1);

        $this->assertSame('delivered', $a->fresh()->delivery_status);
        $this->assertSame('failed', $b->fresh()->delivery_status);
        $this->assertSame('delivered', $c->fresh()->delivery_status);
    }

    public function test_a_failed_report_stores_the_reason_and_masks_long_digit_runs(): void
    {
        $row = $this->row('SMS-OTP-1');
        $data = json_encode([['requestId' => 'SMS-OTP-1', 'report' => [['number' => '919999999999', 'status' => 'Failed', 'desc' => 'Handset 919999999999 unreachable', 'failedReason' => 'DND', 'date' => '2026-12-17 10:00:00']]]]);

        $this->post($this->url(self::TOKEN), ['data' => $data])->assertOk();

        $row = $row->fresh();
        $this->assertSame('failed', $row->delivery_status);
        $this->assertSame('DND', $row->delivery_failed_reason);
        $this->assertStringNotContainsString('919999999999', (string) $row->delivery_description);
    }

    public function test_a_repeated_report_is_idempotent(): void
    {
        $row = $this->row('SMS-OTP-1');
        $data = $this->payload('SMS-OTP-1', 'Delivered', '2026-12-17 10:00:00');

        $this->post($this->url(self::TOKEN), ['data' => $data])->assertOk()->assertJsonPath('updated', 1);
        $this->post($this->url(self::TOKEN), ['data' => $data])->assertOk()->assertJsonPath('updated', 0)->assertJsonPath('ignored', 1);

        $this->assertSame('delivered', $row->fresh()->delivery_status);
        $this->assertSame(1, SmsSendLog::query()->count());
    }

    public function test_a_terminal_status_is_never_downgraded_to_unknown(): void
    {
        $row = $this->row('SMS-OTP-1');
        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Delivered', '2026-12-17 10:00:00')])->assertOk();

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Something-Odd', '2026-12-17 11:00:00')])->assertOk()->assertJsonPath('ignored', 1);

        $this->assertSame('delivered', $row->fresh()->delivery_status);
        $this->assertSame('Delivered', $row->fresh()->delivery_raw_status);
    }

    public function test_a_later_terminal_report_replaces_an_earlier_one_only_when_newer(): void
    {
        $row = $this->row('SMS-OTP-1');
        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Delivered', '2026-12-17 10:00:00')])->assertOk();

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Failed', '2026-12-17 09:00:00')])->assertOk()->assertJsonPath('updated', 0);
        $this->assertSame('delivered', $row->fresh()->delivery_status);

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Failed', '2026-12-17 12:00:00')])->assertOk()->assertJsonPath('updated', 1);
        $this->assertSame('failed', $row->fresh()->delivery_status);
    }

    public function test_an_unknown_report_status_marks_a_pending_row_unknown(): void
    {
        $row = $this->row('SMS-OTP-1');

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Queued-Somewhere')])->assertOk()->assertJsonPath('updated', 1);

        $this->assertSame('unknown', $row->fresh()->delivery_status);
    }

    public function test_an_unknown_request_id_is_ignored_and_creates_no_row(): void
    {
        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-NOPE', 'Delivered')])
            ->assertOk()->assertExactJson(['status' => 'ok', 'updated' => 0, 'ignored' => 1]);

        $this->assertSame(0, SmsSendLog::query()->count());
    }

    public function test_a_row_whose_send_failed_is_never_updated(): void
    {
        $row = $this->row('SMS-OTP-1', ['status' => 'failed', 'delivery_status' => null]);

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Delivered')])->assertOk()->assertJsonPath('ignored', 1);

        $this->assertNull($row->fresh()->delivery_status);
    }

    public function test_malformed_payloads_answer_422(): void
    {
        $this->post($this->url(self::TOKEN), [])->assertStatus(422);
        $this->post($this->url(self::TOKEN), ['data' => 'not json'])->assertStatus(422);
        $this->post($this->url(self::TOKEN), ['data' => '{"requestId":"x"}'])->assertStatus(422);
        $this->post($this->url(self::TOKEN), ['data' => '[]'])->assertStatus(422);
        $this->post($this->url(self::TOKEN), ['data' => '[{"requestId":"bad id!","report":[]}]'])->assertStatus(422);
        $this->post($this->url(self::TOKEN), ['data' => '[{"requestId":"SMS-OTP-1","report":"x"}]'])->assertStatus(422);
        $this->post($this->url(self::TOKEN), ['data' => '["x"]'])->assertStatus(422);
    }

    public function test_the_item_and_report_caps_answer_422(): void
    {
        $item = static fn (int $i): array => ['requestId' => "SMS-OTP-{$i}", 'report' => []];
        $this->post($this->url(self::TOKEN), ['data' => json_encode(array_map($item, range(1, 501)))])->assertStatus(422);
        $this->post($this->url(self::TOKEN), ['data' => json_encode(array_map($item, range(1, 500)))])->assertOk()->assertJsonPath('ignored', 500);

        $reports = array_fill(0, 21, ['status' => 'Delivered']);
        $this->post($this->url(self::TOKEN), ['data' => json_encode([['requestId' => 'SMS-OTP-1', 'report' => $reports]])])->assertStatus(422);
    }

    public function test_an_oversize_body_answers_422(): void
    {
        $this->postJson($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Delivered'), 'padding' => str_repeat('a', 262200)])->assertStatus(422);
    }

    public function test_a_multipart_body_is_refused_and_an_oversized_data_field_answers_422(): void
    {
        $row = $this->row('SMS-OTP-1');

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Delivered')], ['Content-Type' => 'multipart/form-data; boundary=x'])->assertStatus(422);
        $this->assertSame('pending', $row->fresh()->delivery_status);

        $big = (string) json_encode([['requestId' => 'SMS-OTP-1', 'report' => [['desc' => str_repeat('a', 262200)]]]]);
        $this->post($this->url(self::TOKEN), ['data' => $big])->assertStatus(422);
        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'Delivered')], ['Content-Length' => '999999'])->assertStatus(422);
        $this->assertSame('pending', $row->fresh()->delivery_status);
    }

    public function test_the_webhook_path_skips_string_trimming_and_empty_to_null_conversion(): void
    {
        Route::post('/api/v1/sms/apitxt/delivery-reports/probe/body', static fn (Request $request) => response()->json(['a' => $request->input('a'), 'b' => $request->input('b')]));
        Route::post('/api/v1/other-probe', static fn (Request $request) => response()->json(['a' => $request->input('a'), 'b' => $request->input('b')]));

        $this->postJson('/api/v1/sms/apitxt/delivery-reports/probe/body', ['a' => '  x  ', 'b' => ''])->assertOk()->assertExactJson(['a' => '  x  ', 'b' => '']);
        // Everywhere else the global middleware still applies.
        $this->postJson('/api/v1/other-probe', ['a' => '  x  ', 'b' => ''])->assertOk()->assertExactJson(['a' => 'x', 'b' => null]);
    }

    public function test_classification_table(): void
    {
        $processor = new ApiTxtDeliveryReportProcessor;
        foreach (['Delivered', 'DELIVRD', 'success', 'Successful'] as $raw) {
            $this->assertSame('delivered', $processor->classify($raw));
        }
        foreach (['failed', 'Undelivered', 'UNDELIV', 'rejected', 'expired', 'blocked', 'dnd', 'error'] as $raw) {
            $this->assertSame('failed', $processor->classify($raw));
        }
        foreach (['', 'unknown', 'weird'] as $raw) {
            $this->assertSame('unknown', $processor->classify($raw));
        }
    }

    public function test_new_failure_codes_map_to_failed_and_interim_codes_to_pending(): void
    {
        $processor = new ApiTxtDeliveryReportProcessor;
        foreach (['REJECTD', 'DELETED', 'UNDELIV', 'EXPIRED'] as $raw) {
            $this->assertSame('failed', $processor->classify($raw));
        }
        foreach (['ACCEPTD', 'ENROUTE', 'SUBMITTED', 'PENDING', 'BUFFERED'] as $raw) {
            $this->assertSame('pending', $processor->classify($raw));
        }
        $this->assertSame('unknown', $processor->classify('UNKNOWN'));
    }

    public function test_interim_report_keeps_the_row_pending_and_a_later_final_report_wins(): void
    {
        $row = $this->row('SMS-OTP-1');

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'ENROUTE', '2026-12-17 10:00:00')])->assertOk();
        $this->assertSame('pending', $row->fresh()->delivery_status);
        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'ACCEPTD', '2026-12-17 10:00:05')])->assertOk();
        $this->assertSame('pending', $row->fresh()->delivery_status);

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-1', 'DELIVRD', '2026-12-17 10:00:10')])->assertOk();
        $this->assertSame('delivered', $row->fresh()->delivery_status);
    }

    public function test_an_interim_report_never_downgrades_a_final_status(): void
    {
        $delivered = $this->row('SMS-OTP-D');
        $failed = $this->row('SMS-OTP-F');
        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-D', 'Delivered', '2026-12-17 10:00:00')])->assertOk();
        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-F', 'REJECTD', '2026-12-17 10:00:00')])->assertOk();

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-D', 'ENROUTE', '2026-12-17 11:00:00')])->assertOk();
        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-F', 'BUFFERED', '2026-12-17 11:00:00')])->assertOk();

        $this->assertSame('delivered', $delivered->fresh()->delivery_status);
        $this->assertSame('failed', $failed->fresh()->delivery_status);
    }

    public function test_a_sent_row_without_request_id_is_not_left_pending(): void
    {
        $recorder = app(SmsSendLogRecorder::class);
        $recorder->recordSent(SmsSendReceipt::none('apitxt'), '+919876543210', 'website_login');
        $recorder->recordSent(new SmsSendReceipt(provider: 'apitxt', requestId: 'SMS-OTP-OK'), '+919876543211', 'website_login');

        $none = SmsSendLog::query()->whereNull('request_id')->sole();
        $this->assertSame('unknown', $none->delivery_status);
        $this->assertSame('no_request_id', $none->delivery_failed_reason);
        $this->assertSame('pending', SmsSendLog::query()->where('request_id', 'SMS-OTP-OK')->sole()->delivery_status);
    }

    public function test_stale_sweep_moves_only_pending_rows_older_than_72_hours_and_is_idempotent(): void
    {
        $this->travelTo(now()->startOfSecond());
        $old = $this->row('SMS-OLD', ['created_at' => now()->subHours(72)->subMinute()]);
        $edge = $this->row('SMS-EDGE', ['created_at' => now()->subHours(72)->addMinute()]);
        $done = $this->row('SMS-DONE', ['created_at' => now()->subDays(10), 'delivery_status' => 'delivered']);
        $failedSend = $this->row('SMS-NOSEND', ['created_at' => now()->subDays(10), 'status' => 'failed', 'delivery_status' => null]);

        $this->artisan('sms:expire-stale-delivery')->expectsOutput('Marked 1 stale pending SMS deliveries as unknown.')->assertSuccessful();
        $this->artisan('sms:expire-stale-delivery')->expectsOutput('Marked 0 stale pending SMS deliveries as unknown.')->assertSuccessful();

        $this->assertSame('unknown', $old->fresh()->delivery_status);
        $this->assertSame('pending', $edge->fresh()->delivery_status);
        $this->assertSame('delivered', $done->fresh()->delivery_status);
        $this->assertNull($failedSend->fresh()->delivery_status);
    }

    public function test_stale_sweep_handles_more_rows_than_one_chunk(): void
    {
        $this->travelTo(now()->startOfSecond());
        $stamp = now()->subDays(4)->toDateTimeString();
        $rows = [];
        for ($i = 0; $i < 1203; $i++) {
            $rows[] = ['provider' => 'apitxt', 'request_id' => 'SMS-BULK-'.$i, 'phone_hash' => str_repeat('a', 64), 'status' => 'sent', 'delivery_status' => 'pending', 'created_at' => $stamp, 'updated_at' => $stamp];
        }
        foreach (array_chunk($rows, 300) as $chunk) {
            SmsSendLog::query()->insert($chunk);
        }

        $this->artisan('sms:expire-stale-delivery')->expectsOutput('Marked 1203 stale pending SMS deliveries as unknown.')->assertSuccessful();
        $this->assertSame(0, SmsSendLog::query()->where('delivery_status', 'pending')->count());
    }

    public function test_an_interim_report_after_unknown_is_ignored(): void
    {
        $row = $this->row('SMS-OTP-U', ['delivery_status' => 'unknown', 'delivery_failed_reason' => 'no_report_in_time']);

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-U', 'ENROUTE')])->assertOk();

        $fresh = $row->fresh();
        $this->assertSame('unknown', $fresh->delivery_status);
        $this->assertSame('no_report_in_time', $fresh->delivery_failed_reason);
        $this->assertNull($fresh->delivery_raw_status);
    }

    public function test_a_final_report_after_the_stale_sweep_still_wins(): void
    {
        $row = $this->row('SMS-OTP-L', ['delivery_status' => 'unknown']);

        $this->post($this->url(self::TOKEN), ['data' => $this->payload('SMS-OTP-L', 'DELIVRD')])->assertOk();

        $this->assertSame('delivered', $row->fresh()->delivery_status);
    }

    public function test_stale_sweep_treats_exactly_72_hours_as_not_stale(): void
    {
        $this->travelTo(now()->startOfSecond());
        $exact = $this->row('SMS-EXACT', ['created_at' => now()->subHours(72)]);
        $justOver = $this->row('SMS-OVER', ['created_at' => now()->subHours(72)->subSecond()]);

        $this->artisan('sms:expire-stale-delivery')->expectsOutput('Marked 1 stale pending SMS deliveries as unknown.')->assertSuccessful();

        $this->assertSame('pending', $exact->fresh()->delivery_status);
        $this->assertSame('unknown', $justOver->fresh()->delivery_status);
        $this->assertSame('no_report_in_time', $justOver->fresh()->delivery_failed_reason);
    }

    private function url(string $token): string
    {
        return "/api/v1/sms/apitxt/delivery-reports/{$token}";
    }

    private function payload(string $requestId, string $status, string $date = '2026-12-17 10:00:00'): string
    {
        return (string) json_encode([['requestId' => $requestId, 'report' => [['number' => '91XXXXXXXXXX', 'status' => $status, 'desc' => '', 'failedReason' => '', 'date' => $date]]]]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function row(string $requestId, array $overrides = []): SmsSendLog
    {
        $created = $overrides['created_at'] ?? null;
        unset($overrides['created_at']);
        $row = SmsSendLog::query()->create($overrides + [
            'provider' => 'apitxt', 'purpose' => 'website_login', 'request_id' => $requestId, 'phone_hash' => str_repeat('a', 64),
            'phone_last4' => '3210', 'status' => 'sent', 'delivery_status' => 'pending',
        ]);
        if ($created !== null) {
            SmsSendLog::query()->whereKey($row->id)->update(['created_at' => $created]);
        }

        return $row->fresh();
    }
}
