<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class CallLiveEarningsTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        config(['agora.heartbeat_stale' => 100000]);
    }

    /** @return array{0:User,1:User,2:CallSession} */
    private function liveCall(string $key): array
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        return [$boy, $girl, $this->answeredCall($boy, $girl, 'video', $key)];
    }

    public function test_ongoing_host_earnings_exclude_the_prepaid_unstarted_minute(): void
    {
        // [elapsed seconds, billed minutes, visible host paise]; minute n+1 is prepaid 40 s early.
        // A 40-coin video minute at 0.2 INR/coin and 30% host share is 240 paise.
        foreach ([
            [20, 1, 240],
            [95, 3, 480],
            [60, 2, 240],
            [61, 2, 480],
        ] as $i => [$elapsed, $billed, $paise]) {
            [, $girl, $call] = $this->liveCall('live-earn-key-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT));
            $this->travelTo($call->answered_at->toImmutable()->addSeconds($elapsed));
            $amount = intdiv($paise, 100).'.'.str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT);

            $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")
                ->assertOk()
                ->assertJsonPath('data.call.status', 'ongoing')
                ->assertJsonPath('data.call.billed_minutes', $billed)
                ->assertJsonPath('data.call.earnings.paise', $paise)
                ->assertJsonPath('data.call.earnings.amount', $amount)
                ->assertJsonPath('data.call.earnings.gift_paise', 0)
                ->assertJsonPath('data.call.earnings.total_paise', $paise)
                ->assertJsonPath('data.call.earnings.total_amount', $amount);
            // Display only: the stored prepaid share is unchanged.
            $this->assertSame($billed * 240, (int) $call->fresh()->host_earnings_paise, "stored host paise at +{$elapsed}s");
            $this->assertSame($billed * 240, $this->earningsBalance($girl));
        }
    }

    public function test_ended_call_reports_its_final_host_earnings_unchanged(): void
    {
        [$boy, $girl, $call] = $this->liveCall('live-earn-key-ended');
        $t0 = $call->answered_at->toImmutable();

        // At +95 s minute 3 is prepaid (720 paise), then hanging up reverses the unstarted minute to 480.
        $this->travelTo($t0->copy()->addSeconds(95));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.billed_minutes', 3);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $this->assertSame(480, (int) $call->fresh()->host_earnings_paise);
        $this->travelTo(Carbon::instance($t0)->addSeconds(96));
        $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.status', 'ended')
            ->assertJsonPath('data.call.earnings.paise', 480)
            ->assertJsonPath('data.call.earnings.amount', '4.80')
            ->assertJsonPath('data.call.earnings.total_paise', 480)
            ->assertJsonPath('data.call.earnings.total_amount', '4.80');
    }

    public function test_caller_payload_earnings_stays_null(): void
    {
        [$boy, , $call] = $this->liveCall('live-earn-key-caller');

        $this->travelTo($call->answered_at->toImmutable()->addSeconds(20));
        $response = $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->assertArrayHasKey('earnings', $response->json('data.call'));
        $this->assertNull($response->json('data.call.earnings'));
    }
}
