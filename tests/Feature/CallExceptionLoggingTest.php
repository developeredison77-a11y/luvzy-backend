<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Calls\CallException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class CallExceptionLoggingTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        config(['agora.heartbeat_stale' => 100000]);
    }

    public function test_a_409_call_exception_is_logged_as_info_and_not_reported_as_an_error(): void
    {
        Log::spy();
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->answeredCall($boy, $girl);

        // Starting another call while the host is busy refuses with a 409 CallException.
        $this->actingAs($boy)->postJson('/api/v1/calls', [
            'type' => 'video',
            'callee_id' => $girl->id,
            'idempotency_key' => 'call-key-000002',
        ])->assertStatus(409)->assertJsonPath('message', 'This host is busy on another call.');

        Log::shouldHaveReceived('info')->once()->withArgs(function (string $message, array $context = []) use ($boy): bool {
            return $message === 'Call request refused.'
                && ($context['status'] ?? null) === 409
                && ($context['user_id'] ?? null) === $boy->id
                && ($context['message'] ?? '') !== '';
        });
        Log::shouldNotHaveReceived('error');
    }

    public function test_a_503_call_exception_keeps_default_error_reporting(): void
    {
        Log::spy();
        $boy = $this->boy(1000);
        config(['agora.app_id' => '', 'agora.app_certificate' => '']);

        $this->actingAs($boy)->postJson('/api/v1/calls', [
            'type' => 'video',
            'callee_id' => $this->girl()->id,
            'idempotency_key' => 'call-key-000001',
        ])->assertStatus(503)->assertJsonPath('message', 'Calling is not configured yet.');

        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context = []): bool {
            return ($context['exception'] ?? null) instanceof CallException;
        });
        Log::shouldNotHaveReceived('info', ['Call request refused.', \Mockery::any()]);
    }
}
