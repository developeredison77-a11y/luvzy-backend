<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\BanCallChannel;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Calls\AgoraChannelBanException;
use App\Services\Calls\AgoraChannelControlService;
use App\Services\Calls\CallBillingService;
use App\Services\Calls\CallService;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PDOException;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Agora channel ban (REST kicking rule) once a call reaches a terminal state. Fake credentials only. */
final class AgoraChannelBanTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const CUSTOMER_ID = 'test-customer-id-0001';

    private const CUSTOMER_SECRET = 'test-customer-secret-0002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        $this->enableBans();
    }

    protected function tearDown(): void
    {
        CallSession::clearBootedModels();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ request shape and configuration

    public function test_ban_request_has_the_documented_url_method_headers_and_body(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'id' => 7])]);

        app(AgoraChannelControlService::class)->banChannel('lvz_5_abcdef');

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.agora.io/dev/v1/kicking-rule'
                && $request->header('Authorization') === ['Basic '.base64_encode(self::CUSTOMER_ID.':'.self::CUSTOMER_SECRET)]
                && str_starts_with($request->header('Content-Type')[0] ?? '', 'application/json')
                && $request->data() === [
                    'appid' => self::APP_ID,
                    'cname' => 'lvz_5_abcdef',
                    'time' => 3720,
                    'privileges' => ['join_channel'],
                ];
        });
    }

    public function test_ban_length_outlives_the_longest_token_and_stays_within_agora_limits(): void
    {
        $service = app(AgoraChannelControlService::class);

        config(['agora.token_ttl' => 3600]);
        $this->assertSame(3720, $service->banSeconds());
        config(['agora.token_ttl' => 1_000_000]);
        $this->assertSame(86430, $service->banSeconds());
        config(['agora.token_ttl' => 5]);
        $this->assertSame(180, $service->banSeconds(), 'tokens are never issued below 60 s, so the ban covers 60 s + margin');
    }

    public function test_the_rest_base_url_is_configurable(): void
    {
        config(['agora.rest.base_url' => 'https://api.sd-rtn.com/']);
        Http::fake(['*' => Http::response(['status' => 'success', 'id' => 1])]);

        app(AgoraChannelControlService::class)->banChannel('lvz_1_x');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.sd-rtn.com/dev/v1/kicking-rule');
    }

    public function test_enabled_requires_the_app_id_and_both_rest_credentials(): void
    {
        $service = app(AgoraChannelControlService::class);
        $this->assertTrue($service->enabled());

        foreach (['agora.rest.customer_id', 'agora.rest.customer_secret', 'agora.app_id'] as $key) {
            $original = config($key);
            foreach ([null, '', '   '] as $blank) {
                config([$key => $blank]);
                $this->assertFalse($service->enabled(), "{$key} = ".var_export($blank, true));
            }
            config([$key => $original]);
        }
    }

    public function test_no_ban_is_queued_when_the_rest_credentials_are_missing(): void
    {
        config(['agora.rest.customer_secret' => null]);
        Queue::fake();
        Http::fake();
        $boy = $this->boy(200);
        $girl = $this->girl(false);
        $call = $this->answeredCall($boy, $girl);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $this->assertSame('ended', $call->fresh()->status);
        Queue::assertNotPushed(BanCallChannel::class);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ one ban per terminal transition

    public function test_hangup_queues_exactly_one_ban_for_the_calls_channel(): void
    {
        Queue::fake();
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        Queue::assertNotPushed(BanCallChannel::class);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end")->assertOk()->assertJsonPath('data.call.end_reason', 'hangup');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $this->assertBanQueuedOnce($call);
    }

    public function test_insufficient_balance_queues_a_ban(): void
    {
        Queue::fake();
        $boy = $this->boy(40);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travel(15)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        Queue::assertNotPushed(BanCallChannel::class);
        $this->travel(46)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();

        $this->assertSame('insufficient_balance', $call->fresh()->end_reason);
        $this->assertBanQueuedOnce($call);
    }

    public function test_connection_loss_found_by_the_sweeper_queues_a_ban(): void
    {
        Queue::fake();
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travel(61)->seconds();
        $this->artisan('calls:sweep')->assertSuccessful();

        $this->assertSame('connection_lost', $call->fresh()->end_reason);
        $this->assertBanQueuedOnce($call);
    }

    public function test_a_missed_call_queues_a_ban(): void
    {
        Queue::fake();
        $boy = $this->boy(500);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        Queue::assertNotPushed(BanCallChannel::class);

        $this->travel(46)->seconds();
        $this->artisan('calls:sweep')->assertSuccessful();
        $this->artisan('calls:sweep')->assertSuccessful();

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame('missed', $call->status);
        $this->assertSame('timeout', $call->end_reason);
        $this->assertBanQueuedOnce($call);
    }

    public function test_a_rejected_call_queues_a_ban(): void
    {
        Queue::fake();
        $boy = $this->boy(500);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();

        $this->assertBanQueuedOnce(CallSession::query()->findOrFail($id));
    }

    public function test_a_cancelled_call_queues_a_ban(): void
    {
        Queue::fake();
        $boy = $this->boy(500);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/cancel")->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/cancel")->assertOk();

        $this->assertBanQueuedOnce(CallSession::query()->findOrFail($id));
    }

    public function test_a_failed_call_queues_a_ban(): void
    {
        Queue::fake();
        $boy = $this->boy(500);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->block($girl, $boy);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertForbidden();

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame('failed', $call->status);
        $this->assertSame('blocked', $call->end_reason);
        $this->assertBanQueuedOnce($call);
    }

    public function test_ending_calls_of_a_suspended_member_queues_one_ban_per_call(): void
    {
        Queue::fake();
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        app(CallService::class)->endActiveCallsFor(User::query()->findOrFail($girl->id));

        $this->assertSame('ineligible', $call->fresh()->end_reason);
        $this->assertBanQueuedOnce($call);
    }

    public function test_the_whole_flow_sends_the_ban_to_agora_when_the_queue_runs(): void
    {
        // QUEUE_CONNECTION is sync in tests: the job runs right after the commit.
        Http::fake(['*' => Http::response(['status' => 'success', 'id' => 1])]);
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        Http::assertNothingSent();

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->data()['cname'] === $call->channel_name);
    }

    public function test_a_queue_outage_never_turns_a_committed_end_into_an_error(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $logged = [];
        Log::listen(function ($event) use (&$logged): void {
            $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        // The default queue points at a table that does not exist, so pushing the job throws.
        config(['queue.default' => 'broken', 'queue.connections.broken' => ['driver' => 'database', 'table' => 'missing_jobs_table', 'queue' => 'default', 'retry_after' => 90]]);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk()->assertJsonPath('data.call.status', 'ended');

        $this->assertSame('ended', $call->fresh()->status);
        $ours = array_values(array_filter($logged, fn (string $line): bool => str_contains($line, 'Agora channel ban could not be queued')));
        $this->assertCount(1, $ours);
        $all = $ours[0];
        $this->assertStringContainsString('{"call_id":'.$call->id.',', $all);
        $this->assertStringNotContainsString(self::CUSTOMER_SECRET, $all);
        $this->assertStringNotContainsString('missing_jobs_table', $all, 'only the exception class is logged, not its message');
    }

    // ------------------------------------------------------------------ transactions

    public function test_a_rolled_back_terminal_transition_dispatches_nothing_and_a_deadlock_retry_dispatches_once(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->leaveTestTransaction(); // real transactions from here on
        Queue::fake();
        $billing = app(CallBillingService::class);

        // A plain failure rolls the transition back: nothing may be dispatched.
        try {
            DB::transaction(function () use ($billing, $call): void {
                $billing->finish(CallSession::query()->lockForUpdate()->findOrFail($call->id), CallSession::STATUS_ENDED, 'hangup', now(), $call->callee_id);
                throw new \RuntimeException('boom');
            });
            $this->fail('The exception should have propagated.');
        } catch (\RuntimeException) {
        }
        Queue::assertNotPushed(BanCallChannel::class);
        $this->assertSame('ongoing', $call->fresh()->status);

        // MySQL picks the first attempt as a deadlock victim after the transition was written; the retry commits.
        $attempts = 0;
        DB::transaction(function () use ($billing, $call, &$attempts): void {
            $attempts++;
            $billing->finish(CallSession::query()->lockForUpdate()->findOrFail($call->id), CallSession::STATUS_ENDED, 'hangup', now(), $call->callee_id);
            if ($attempts === 1) {
                throw new QueryException('sqlite', 'update `call_sessions`', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001));
            }
        }, attempts: 2);

        $this->assertSame(2, $attempts);
        $this->assertSame('ended', $call->fresh()->status);
        $this->assertBanQueuedOnce($call);
    }

    // ------------------------------------------------------------------ job behaviour

    public function test_the_job_does_nothing_for_a_call_that_is_not_terminal(): void
    {
        Http::fake();
        $boy = $this->boy(200);
        $girl = $this->girl();
        $ongoing = $this->answeredCall($boy, $girl);
        $ringing = CallSession::query()->findOrFail($this->startVideoCall($this->boy(200), $this->girl(), 'call-key-000002')['call']['id']);

        foreach ([$ongoing, $ringing] as $call) {
            (new BanCallChannel($call->id))->handle(app(AgoraChannelControlService::class));
        }
        (new BanCallChannel(999_999))->handle(app(AgoraChannelControlService::class));

        Http::assertNothingSent();
    }

    public function test_the_job_does_nothing_when_the_service_became_disabled(): void
    {
        Http::fake();
        $call = $this->terminalCall();
        config(['agora.rest.customer_id' => '']);

        (new BanCallChannel($call->id))->handle(app(AgoraChannelControlService::class));

        Http::assertNothingSent();
    }

    public function test_the_job_bans_the_channel_of_a_terminal_call(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'id' => 9])]);
        $call = $this->terminalCall();

        (new BanCallChannel($call->id))->handle(app(AgoraChannelControlService::class));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->data()['cname'] === $call->channel_name);
    }

    public function test_banning_an_already_banned_channel_is_idempotent_and_changes_no_call_state(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'id' => 9])]);
        $call = $this->terminalCall();
        $before = $call->fresh()->only(['status', 'end_reason', 'billed_minutes', 'coins_charged', 'ended_at']);

        (new BanCallChannel($call->id))->handle(app(AgoraChannelControlService::class));
        (new BanCallChannel($call->id))->handle(app(AgoraChannelControlService::class));

        Http::assertSentCount(2);
        $this->assertEquals($before, $call->fresh()->only(array_keys($before)));
    }

    public function test_the_queued_job_payload_carries_only_the_call_id(): void
    {
        $job = new BanCallChannel(42);
        $serialized = serialize($job);

        $this->assertSame(['callId' => 42], array_intersect_key(get_object_vars($job), ['callId' => 1]));
        foreach ([self::CUSTOMER_SECRET, self::CUSTOMER_ID, self::APP_CERTIFICATE, 'Authorization', 'Basic '] as $needle) {
            $this->assertStringNotContainsString($needle, $serialized);
        }
        $properties = array_keys(get_object_vars($job));
        foreach ($properties as $name) {
            $this->assertNotContains($name, ['secret', 'customerSecret', 'token', 'headers', 'credentials']);
        }
    }

    public function test_an_exhausted_job_does_not_leak_credentials_into_the_failed_jobs_payload(): void
    {
        $call = $this->terminalCall();
        $this->fakeAgora(['message' => 'bad '.self::CUSTOMER_SECRET], 500);
        $exception = $this->banFailure($call);

        $this->assertStringNotContainsString(self::CUSTOMER_SECRET, $exception->getMessage().$exception->getTraceAsString());
        $this->assertStringNotContainsString(base64_encode(self::CUSTOMER_ID.':'.self::CUSTOMER_SECRET), $exception->getMessage().$exception->getTraceAsString());
    }

    public function test_rate_limits_server_errors_and_connection_failures_are_retryable(): void
    {
        $call = $this->terminalCall();

        foreach ([429, 500, 502, 503] as $status) {
            $this->fakeAgora(['message' => 'try later'], $status);
            $exception = $this->banFailure($call);
            $this->assertTrue($exception->retryable, "HTTP {$status}");
            $this->assertSame($status, $exception->status);
        }

        Http::swap(new HttpFactory);
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));
        $exception = $this->banFailure($call);
        $this->assertTrue($exception->retryable);
        $this->assertNull($exception->status);
    }

    public function test_client_errors_and_an_unexpected_success_body_are_not_retryable(): void
    {
        $call = $this->terminalCall();

        foreach ([400, 401, 403, 404] as $status) {
            $this->fakeAgora(['message' => 'nope'], $status);
            $this->assertFalse($this->banFailure($call)->retryable, "HTTP {$status}");
        }

        $this->fakeAgora(['status' => 'failed'], 200);
        $this->assertFalse($this->banFailure($call)->retryable);
    }

    public function test_a_non_retryable_failure_fails_the_job_once_without_throwing(): void
    {
        Http::fake(['*' => Http::response(['message' => 'invalid credentials'], 401)]);
        $call = $this->terminalCall();
        $job = new BanCallChannel($call->id);
        $queueJob = \Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('fail')->once();
        $job->setJob($queueJob);

        $job->handle(app(AgoraChannelControlService::class));

        Http::assertSentCount(1);
    }

    public function test_a_retryable_failure_is_thrown_so_the_queue_retries_with_backoff(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $call = $this->terminalCall();
        $job = new BanCallChannel($call->id);
        $queueJob = \Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('fail')->never();
        $job->setJob($queueJob);

        try {
            $job->handle(app(AgoraChannelControlService::class));
            $this->fail('A retryable failure must be thrown.');
        } catch (AgoraChannelBanException $exception) {
            $this->assertTrue($exception->retryable);
        }
        $this->assertSame(5, $job->tries);
        $this->assertSame([5, 15, 30, 60], $job->backoff());
    }

    public function test_credentials_and_the_authorization_header_never_reach_the_logs(): void
    {
        $logged = [];
        Log::listen(function ($event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        $longMessage = 'invalid '.str_repeat('x', 400).' '.self::CUSTOMER_SECRET;
        $call = $this->terminalCall();
        $queueJob = \Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('fail');

        foreach ([[401, ['message' => $longMessage]], [429, ['message' => 'slow down']]] as [$status, $body]) {
            $this->fakeAgora($body, $status);
            $job = new BanCallChannel($call->id);
            $job->setJob($queueJob);
            try {
                $job->handle(app(AgoraChannelControlService::class));
            } catch (AgoraChannelBanException) {
            }
        }

        $this->assertNotEmpty($logged);
        $all = implode("\n", $logged);
        foreach ([self::CUSTOMER_SECRET, self::CUSTOMER_ID, base64_encode(self::CUSTOMER_ID.':'.self::CUSTOMER_SECRET), self::APP_CERTIFICATE, 'Authorization', 'Basic '] as $needle) {
            $this->assertStringNotContainsString($needle, $all);
        }
        $this->assertStringContainsString($call->channel_name, $all);
        $this->assertStringContainsString((string) $call->id, $all);
        $this->assertStringContainsString('401', $all);
        $this->assertStringNotContainsString(str_repeat('x', 200), $all, 'the Agora message is truncated');
    }

    // ------------------------------------------------------------------ helpers

    private function enableBans(): void
    {
        config([
            'agora.rest.customer_id' => self::CUSTOMER_ID,
            'agora.rest.customer_secret' => self::CUSTOMER_SECRET,
            'agora.rest.base_url' => 'https://api.agora.io',
        ]);
    }

    private function assertBanQueuedOnce(CallSession $call): void
    {
        Queue::assertPushed(BanCallChannel::class, 1);
        Queue::assertPushed(BanCallChannel::class, fn (BanCallChannel $job): bool => $job->callId === $call->id);
    }

    /** A hung-up call, created with bans disabled so no job ran. */
    private function terminalCall(): CallSession
    {
        config(['agora.rest.customer_secret' => null]);
        $boy = $this->boy(200);
        $girl = $this->girl(false);
        $call = $this->answeredCall($boy, $girl);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->enableBans();

        return $call->fresh();
    }

    /** Replace earlier fakes: the first matching Http::fake stub always wins. */
    private function fakeAgora(array $body, int $status): void
    {
        Http::swap(new HttpFactory);
        Http::fake(['*' => Http::response($body, $status)]);
    }

    private function banFailure(CallSession $call): AgoraChannelBanException
    {
        try {
            app(AgoraChannelControlService::class)->banChannel($call->channel_name);
        } catch (AgoraChannelBanException $exception) {
            return $exception;
        }
        $this->fail('Expected the ban to fail.');
    }

    private function leaveTestTransaction(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::commit();
        }
        // The test framework's manager runs after-commit callbacks as if its wrapping transaction was still open.
        // Production uses the base manager, which defers them to the real commit and drops them on rollback.
        DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    }
}
