<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Calls\CallException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class CallExceptionLoggingTest extends TestCase
{
    public function test_a_refused_call_request_is_logged_at_info_and_not_as_an_error(): void
    {
        Log::spy();

        app(ExceptionHandler::class)->report(new CallException(409, 'Already in a call.'));

        Log::shouldHaveReceived('info')->once()->with('Call request refused.', ['status' => 409, 'message' => 'Already in a call.']);
        Log::shouldNotHaveReceived('error');
    }

    public function test_a_server_side_call_failure_is_still_reported_as_an_error(): void
    {
        Log::spy();

        app(ExceptionHandler::class)->report(CallException::notConfigured());

        Log::shouldNotHaveReceived('info', ['Call request refused.', \Mockery::any()]);
        Log::shouldHaveReceived('error')->once();
    }
}
