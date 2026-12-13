<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Events\MemberPageUpdated;
use App\Jobs\SendCallPush;
use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\CallSession;
use App\Models\WalletLedgerEntry;
use App\Services\Calls\CallException;
use App\Services\Calls\CallRatingService;
use App\Services\Calls\CallService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class AdminEndCallTest extends TestCase
{
    use AdminFinanceFixtures;
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_permission_is_granted_to_super_admin_and_operations_admin_only(): void
    {
        $roles = fn (string $slug): array => AdminRole::query()->where('slug', $slug)->firstOrFail()->permissions()->pluck('slug')->all();

        $this->assertContains('calls.end', $roles('super-admin'));
        $this->assertContains('calls.end', $roles('operations-admin'));
        $this->assertNotContains('calls.end', $roles('finance-manager'));
        $this->assertNotContains('calls.end', $roles('customer-support'));
    }

    public function test_ending_an_ongoing_call_settles_exactly_like_a_normal_hang_up(): void
    {
        $boyA = $this->boy(200);
        $girlA = $this->girl();
        $boyB = $this->boy(200);
        $girlB = $this->girl();
        $normal = $this->answeredCall($boyA, $girlA, 'video', 'call-key-normal1');
        $cut = $this->answeredCall($boyB, $girlB, 'video', 'call-key-admin01');
        // Heartbeats keep both calls alive (a call silent for 60s is already over), then 25 more seconds pass.
        $this->travel(50)->seconds();
        foreach ([[$boyA, $girlA, $normal], [$boyB, $girlB, $cut]] as [$boy, $girl, $call]) {
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
            $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        }
        $this->travel(25)->seconds();

        $this->actingAs($boyA)->postJson("/api/v1/calls/{$normal->id}/end")->assertOk();
        $this->loginAs('operations-admin');
        $this->post("/admin/calls/{$cut->id}/end", ['reason' => 'Abusive behaviour reported'])->assertRedirect()->assertSessionHas('success', 'Call ended.');

        $normal = $normal->fresh();
        $cut = $cut->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $cut->status);
        $this->assertSame('admin_ended', $cut->end_reason);
        $this->assertNull($cut->ended_by_user_id);
        $this->assertSame($normal->billed_minutes, $cut->billed_minutes);
        $this->assertSame($normal->coins_charged, $cut->coins_charged);
        $this->assertSame($normal->host_earnings_paise, $cut->host_earnings_paise);
        $this->assertSame(2, $cut->billed_minutes);
        $this->assertSame($this->coinBalance($boyA), $this->coinBalance($boyB));
        $this->assertSame(120, $this->coinBalance($boyB));
        $this->assertSame($this->earningsBalance($girlA), $this->earningsBalance($girlB));
        $this->assertSame(480, $this->earningsBalance($girlB));
        $this->assertSame(
            WalletLedgerEntry::query()->where('reference_id', (string) $normal->id)->count(),
            WalletLedgerEntry::query()->where('reference_id', (string) $cut->id)->count(),
        );
    }

    public function test_ending_a_ringing_call_closes_it_unbilled_as_failed_and_cancels_the_ring(): void
    {
        config(['services.fcm.enabled' => true, 'services.fcm.project_id' => 'proj-1']);
        $boy = $this->boy(200);
        $girl = $this->girl();
        Queue::fake();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->loginAs('super-admin');

        $this->post("/admin/calls/{$id}/end", ['reason' => 'Test cut'])->assertRedirect();

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame(CallSession::STATUS_FAILED, $call->status);
        $this->assertSame('admin_ended', $call->end_reason);
        $this->assertSame(0, $call->billed_minutes);
        $this->assertSame(200, $this->coinBalance($boy));
        $this->assertSame(0, $this->earningsBalance($girl));
        Queue::assertPushedOn('push', SendCallPush::class, fn (SendCallPush $job): bool => $job->callId === $id && $job->kind === SendCallPush::KIND_CANCEL);
    }

    public function test_both_participants_are_told_at_once(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->loginAs('operations-admin');
        Event::fake([MemberPageUpdated::class]);

        $this->post("/admin/calls/{$call->id}/end", ['reason' => 'Policy breach'])->assertRedirect();

        foreach ([$boy, $girl] as $member) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $member->id && in_array('calls', $event->resources, true));
        }
    }

    public function test_an_already_ended_call_is_a_422_and_is_never_settled_twice(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->loginAs('operations-admin');
        $this->post("/admin/calls/{$call->id}/end", ['reason' => 'First cut'])->assertRedirect();
        $balance = $this->coinBalance($boy);
        $earned = $this->earningsBalance($girl);
        $endedAt = $call->fresh()->ended_at;
        $this->travel(120)->seconds();

        $this->postJson("/admin/calls/{$call->id}/end", ['reason' => 'Second cut'])
            ->assertStatus(422)->assertJsonValidationErrors(['call'])->assertJsonPath('errors.call.0', 'This call has already ended.');

        $this->assertSame($balance, $this->coinBalance($boy));
        $this->assertSame($earned, $this->earningsBalance($girl));
        $this->assertEquals($endedAt, $call->fresh()->ended_at);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'calls.ended_by_admin')->count());
    }

    public function test_a_finished_call_is_rejected_whatever_its_status(): void
    {
        $call = $this->callSession($this->boy(), $this->girl(), ['status' => CallSession::STATUS_MISSED]);
        $this->loginAs('super-admin');

        $this->postJson("/admin/calls/{$call->id}/end", ['reason' => 'Too late'])->assertStatus(422)->assertJsonValidationErrors(['call']);
    }

    public function test_it_is_forbidden_without_the_calls_end_permission(): void
    {
        $call = $this->answeredCall($this->boy(200), $this->girl());
        $this->loginWithPermissions(['calls.view']);

        $this->post("/admin/calls/{$call->id}/end", ['reason' => 'No right'])->assertForbidden();

        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'calls.ended_by_admin')->count());
    }

    public function test_the_route_needs_permission_throttle_and_a_recent_mfa_check(): void
    {
        $middleware = Route::getRoutes()->getByName('admin.calls.end')->gatherMiddleware();

        $this->assertContains('admin.permission:calls.end', $middleware);
        $this->assertContains('admin.mfa.recent', $middleware);
        $this->assertContains('throttle:20,1', $middleware);
    }

    public function test_a_stale_mfa_check_blocks_the_action(): void
    {
        $call = $this->answeredCall($this->boy(200), $this->girl());
        $this->loginAs('operations-admin');
        config(['admin.mfa.enforced' => true]);

        $response = $this->postJson("/admin/calls/{$call->id}/end", ['reason' => 'Needs step-up']);

        $this->assertContains($response->getStatusCode(), [302, 303, 423]);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
    }

    public function test_the_reason_is_required_and_capped(): void
    {
        $call = $this->answeredCall($this->boy(200), $this->girl());
        $this->loginAs('operations-admin');

        $this->postJson("/admin/calls/{$call->id}/end", [])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->postJson("/admin/calls/{$call->id}/end", ['reason' => '   '])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->postJson("/admin/calls/{$call->id}/end", ['reason' => str_repeat('a', 1001)])->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
    }

    public function test_the_audit_row_records_status_before_and_after_and_the_reason(): void
    {
        $call = $this->answeredCall($this->boy(200), $this->girl());
        $admin = $this->loginAs('operations-admin');

        $this->post("/admin/calls/{$call->id}/end", ['reason' => '  Harassment report #12 '])->assertRedirect();

        $log = AdminAuditLog::query()->where('action', 'calls.ended_by_admin')->firstOrFail();
        $this->assertSame($admin->id, $log->admin_user_id);
        $this->assertSame(CallSession::class, $log->subject_type);
        $this->assertSame((string) $call->id, $log->subject_id);
        $this->assertSame('Harassment report #12', $log->reason);
        $this->assertSame('ongoing', $log->before_values['status']);
        $this->assertSame('ended', $log->after_values['status']);
        $this->assertSame('admin_ended', $log->after_values['end_reason']);
    }

    public function test_list_and_detail_expose_the_end_call_ability_to_operations_admin(): void
    {
        $call = $this->callSession($this->boy(), $this->girl(), ['status' => CallSession::STATUS_ONGOING]);
        $this->loginAs('operations-admin');

        $this->get('/admin/calls')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Admin/Calls/Index')->where('can.endCall', true));
        $this->get("/admin/calls/{$call->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('Admin/Calls/Show')->where('can.endCall', true));
    }

    public function test_list_and_detail_hide_the_end_call_ability_without_the_permission(): void
    {
        $call = $this->callSession($this->boy(), $this->girl(), ['status' => CallSession::STATUS_ONGOING]);
        $this->loginAs('finance-manager');

        $this->get('/admin/calls')->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.endCall', false));
        $this->get("/admin/calls/{$call->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.endCall', false));
    }

    /** @return array{0: AppModelsUser, 1: AppModelsUser, 2: CallSession, 3: CarbonCarbonInterface} an answered call the admin cut mid-second, at a whole second plus 0.4s */
    private function adminCutCall(): array
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(50)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->travel(25)->seconds();
        $this->travelTo(now()->addMicroseconds(400000));
        $this->loginAs('operations-admin');
        $this->post("/admin/calls/{$call->id}/end", ['reason' => 'Cut mid-second'])->assertRedirect();
        $call = $call->fresh();
        $this->assertSame(400000, $call->ended_at->micro);

        return [$boy, $girl, $call, $call->ended_at];
    }

    public function test_the_leave_echoes_of_an_admin_cut_change_nothing(): void
    {
        [$boy, $girl, $call, $endedAt] = $this->adminCutCall();
        $coins = $this->coinBalance($boy);
        $earned = $this->earningsBalance($girl);

        foreach ([[$boy, CallService::LEAVE_KICKED], [$girl, CallService::LEAVE_KICKED], [$boy, CallService::LEAVE_NORMAL], [$girl, CallService::LEAVE_NORMAL]] as [$who, $reason]) {
            app(CallService::class)->handleProviderLeave($call->channel_name, $who->id, $reason, $endedAt->startOfSecond());
        }

        $after = $call->fresh();
        $this->assertSame('admin_ended', $after->end_reason);
        $this->assertNull($after->ended_by_user_id);
        $this->assertEquals($endedAt, $after->ended_at);
        $this->assertSame($call->billed_minutes, $after->billed_minutes);
        $this->assertSame($coins, $this->coinBalance($boy));
        $this->assertSame($earned, $this->earningsBalance($girl));
    }

    public function test_a_genuine_earlier_leave_still_reconciles_billing_but_keeps_the_admin_reason(): void
    {
        [$boy, $girl, $call, $endedAt] = $this->adminCutCall();
        $this->assertSame(2, $call->billed_minutes);
        $left = $call->answered_at->addSeconds(55);

        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $left);

        $after = $call->fresh();
        $this->assertSame('admin_ended', $after->end_reason);
        $this->assertNull($after->ended_by_user_id);
        $this->assertEquals($left, $after->ended_at);
        $this->assertSame(160, $this->coinBalance($boy), 'Minute 2 had not started at the genuine leave and is refunded.');
    }

    public function test_an_admin_ended_call_is_never_offered_for_rating(): void
    {
        [$boy, , $call] = $this->adminCutCall();
        $ratings = app(CallRatingService::class);

        $this->assertFalse($ratings->canRate($call, $boy));
        $this->expectException(CallException::class);
        $ratings->rate($boy, $call, 5, null);
    }
}
