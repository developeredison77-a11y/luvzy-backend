<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** The age lock (member.adult) never cuts a call that is already ongoing, and never lets a new one start. */
final class AdultMemberOngoingCallTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    public function test_a_member_who_becomes_locked_mid_call_keeps_it_alive_and_hangs_up(): void
    {
        foreach ([null, now()->subYears(17)->toDateString()] as $birthDate) {
            [$boy, $girl] = [$this->boy(500), $this->girl()];
            $call = $this->answeredCall($boy, $girl);
            $boy->profile()->first()->update(['date_of_birth' => $birthDate]);
            $code = $birthDate === null ? 'date_of_birth_required' : 'age_restricted';
            $this->actingAs($boy->fresh());

            $this->getJson("/api/v1/calls/{$call->id}")->assertOk();
            $this->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
            $this->postJson("/api/v1/calls/{$call->id}/token")->assertOk();
            $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'locked-call-0001'])
                ->assertForbidden()->assertJsonPath('code', $code);
            $this->postJson('/api/v1/calls/random-match', ['type' => 'video'])->assertForbidden()->assertJsonPath('code', $code);
            $this->postJson("/api/v1/calls/{$call->id}/accept")->assertForbidden()->assertJsonPath('code', $code);
            $this->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
            $this->assertSame(CallSession::STATUS_ENDED, $call->fresh()->status);
        }
    }

    public function test_a_locked_member_gets_no_token_for_a_call_that_is_not_ongoing(): void
    {
        [$boy, $girl] = [$this->boy(500), $this->girl()];
        $call = CallSession::query()->create(['caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'direct', 'status' => CallSession::STATUS_RINGING, 'channel_name' => 'lvz_age', 'idempotency_key' => 'age-lock-ringing', 'ring_expires_at' => now()->addMinute()]);
        DB::table('user_profiles')->where('user_id', $boy->id)->update(['date_of_birth_confirmed_at' => null]);

        $this->actingAs($boy->fresh())->postJson("/api/v1/calls/{$call->id}/token")->assertForbidden();
    }
}
