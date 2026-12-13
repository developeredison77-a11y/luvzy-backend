<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Push\FcmAccessTokenProvider;
use App\Services\Push\FcmClient;
use App\Services\Push\FcmResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FcmClientTest extends TestCase
{
    private const URL = 'https://fcm.googleapis.com/v1/projects/proj-1/messages:send';

    private object $tokens;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokens = new class implements FcmAccessTokenProvider
        {
            public int $forgotten = 0;

            public function token(): string
            {
                return 'bearer-abc';
            }

            public function forget(): void
            {
                $this->forgotten++;
            }
        };
    }

    private function client(): FcmClient
    {
        return new FcmClient($this->tokens, 'proj-1');
    }

    public function test_posts_the_message_to_the_v1_endpoint_with_the_bearer(): void
    {
        Http::fake([self::URL => Http::response(['name' => 'projects/proj-1/messages/1'], 200)]);

        $result = $this->client()->send(['fid' => 'fid-1', 'data' => ['a' => 'b'], 'android' => ['priority' => 'HIGH', 'ttl' => '45s']]);

        $this->assertSame(FcmResult::Sent, $result);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::URL
            && $request->hasHeader('Authorization', 'Bearer bearer-abc')
            && $request->data() === ['message' => ['fid' => 'fid-1', 'data' => ['a' => 'b'], 'android' => ['priority' => 'HIGH', 'ttl' => '45s']]]);
    }

    /** @return array<string,array{int,array<string,mixed>,FcmResult}> */
    public static function errors(): array
    {
        return [
            '404 not found' => [404, ['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], FcmResult::Unregistered],
            'unregistered code' => [400, ['error' => ['status' => 'FAILED_PRECONDITION', 'details' => [['errorCode' => 'UNREGISTERED']]]], FcmResult::Unregistered],
            'invalid target' => [400, ['error' => ['status' => 'INVALID_ARGUMENT', 'details' => [['fieldViolations' => [['field' => 'message.fid']]]]]], FcmResult::Unregistered],
            'invalid token text' => [400, ['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'The registration token is not a valid FCM registration token']], FcmResult::Unregistered],
            'invalid payload' => [400, ['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'Invalid value at data']], FcmResult::Failed],
            'sender mismatch' => [403, ['error' => ['status' => 'PERMISSION_DENIED', 'details' => [['errorCode' => 'SENDER_ID_MISMATCH']]]], FcmResult::Unregistered],
            'quota' => [429, ['error' => ['status' => 'RESOURCE_EXHAUSTED']], FcmResult::Retryable],
            'server error' => [503, ['error' => ['status' => 'UNAVAILABLE']], FcmResult::Retryable],
            'permission denied' => [403, ['error' => ['status' => 'PERMISSION_DENIED']], FcmResult::Failed],
        ];
    }

    /** @param array<string,mixed> $body */
    #[DataProvider('errors')]
    public function test_classifies_errors(int $status, array $body, FcmResult $expected): void
    {
        Http::fake([self::URL => Http::response($body, $status)]);

        $this->assertSame($expected, $this->client()->send(['fid' => 'fid-1']));
    }

    public function test_401_drops_the_cached_token_and_is_retryable(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['status' => 'UNAUTHENTICATED']], 401)]);

        $this->assertSame(FcmResult::Retryable, $this->client()->send(['fid' => 'fid-1']));
        $this->assertSame(1, $this->tokens->forgotten);
    }

    public function test_a_network_failure_is_retryable(): void
    {
        Http::fake([self::URL => fn () => throw new ConnectionException('down')]);

        $this->assertSame(FcmResult::Retryable, $this->client()->send(['fid' => 'fid-1']));
    }

    public function test_never_logs_the_registration_id(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'fid-secret-123']], 403)]);
        Log::shouldReceive('warning')->once()->withArgs(function (string $message, array $context = []): bool {
            return ! str_contains($message.json_encode($context), 'fid-secret-123');
        });

        $this->assertSame(FcmResult::Failed, $this->client()->send(['fid' => 'fid-secret-123']));
    }
}
