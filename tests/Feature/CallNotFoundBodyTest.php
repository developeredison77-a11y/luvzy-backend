<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** A call that is not yours must look exactly like a call that does not exist, so ids cannot be enumerated. */
final class CallNotFoundBodyTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
    }

    public function test_a_call_of_other_members_answers_with_the_same_status_and_body_as_a_missing_call(): void
    {
        $call = $this->answeredCall($this->boy(500), $this->girl());
        $stranger = $this->boy(100);
        $missing = $call->id + 1000;

        $requests = [
            ['getJson', ''],
            ['deleteJson', ''],
            ['postJson', '/accept'],
            ['postJson', '/reject'],
            ['postJson', '/cancel'],
            ['postJson', '/heartbeat'],
            ['postJson', '/end'],
            ['postJson', '/token'],
        ];
        foreach ($requests as [$method, $suffix]) {
            $notMine = $this->actingAs($stranger)->{$method}("/api/v1/calls/{$call->id}{$suffix}");
            $absent = $this->actingAs($stranger)->{$method}("/api/v1/calls/{$missing}{$suffix}");

            $notMine->assertNotFound();
            $absent->assertNotFound();
            $this->assertSame($absent->getContent(), $notMine->getContent(), "{$method} {$suffix}");
            $this->assertSame('Not found.', $absent->json('message'));
        }
    }
}
