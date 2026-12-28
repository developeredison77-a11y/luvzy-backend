<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\CallSession;
use App\Models\User;
use App\Models\UserReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CallReportTest extends TestCase
{
    use RefreshDatabase;
    use ReportTestSupport;

    public function test_a_call_can_only_be_attached_when_both_members_took_part(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $stranger = $this->member('girl');
        $call = $this->endedCall($boy, $girl);

        $this->actingAs($boy)->postJson('/api/v1/safety/reports', ['user_id' => $stranger->id, 'category' => 'harassment', 'call_id' => $call->id])
            ->assertUnprocessable()->assertJsonValidationErrors('call_id');
        $this->actingAs($this->member('boy'))->postJson('/api/v1/safety/reports', ['user_id' => $girl->id, 'category' => 'harassment', 'call_id' => $call->id])
            ->assertUnprocessable()->assertJsonValidationErrors('call_id');

        $this->actingAs($boy)->postJson('/api/v1/safety/reports', ['user_id' => $girl->id, 'category' => 'serious_safety', 'call_id' => $call->id])
            ->assertCreated();
        $report = UserReport::query()->sole();
        $this->assertSame($call->id, $report->call_session_id);
        $this->assertSame('call', $report->source);
        $this->assertSame('urgent', $report->priority);
        $this->assertFalse($report->is_sensitive);
    }

    public function test_an_unknown_source_is_refused(): void
    {
        $this->actingAs($this->member('boy'))->postJson('/api/v1/safety/reports', [
            'user_id' => $this->member('girl')->id, 'category' => 'spam', 'source' => 'elsewhere',
        ])->assertUnprocessable()->assertJsonValidationErrors('source');
    }

    private function endedCall(User $caller, User $callee): CallSession
    {
        return CallSession::query()->create([
            'caller_id' => $caller->id, 'callee_id' => $callee->id, 'type' => 'video', 'mode' => 'direct',
            'status' => CallSession::STATUS_ENDED, 'channel_name' => 'test-channel', 'rate_coins_per_minute' => 0, 'idempotency_key' => 'test-call',
        ]);
    }
}
