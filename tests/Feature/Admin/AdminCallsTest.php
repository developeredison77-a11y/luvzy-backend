<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\CallSession;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

final class AdminCallsTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_call_routes_are_forbidden_without_the_calls_permission(): void
    {
        $call = $this->callSession($this->member('Boy One'), $this->member('Girl One', '+919000000001'));
        $this->loginAs('customer-support');

        $this->get('/admin/calls')->assertForbidden();
        $this->get('/admin/calls/'.$call->id)->assertForbidden();
    }

    public function test_list_filters_by_status_type_mode_date_and_user_search_and_masks_nothing_it_should_not_show(): void
    {
        $boy = $this->member('Boy One', '+919111111111');
        $girl = $this->member('Girl One', '+919222222222');
        $other = $this->member('Zed Other', '+919333333333');
        $ended = $this->callSession($boy, $girl);
        $missed = $this->callSession($boy, $girl, ['status' => CallSession::STATUS_MISSED, 'type' => 'audio', 'mode' => 'random', 'is_billable' => false, 'billed_minutes' => 0, 'coins_charged' => 0, 'host_earnings_paise' => 0, 'answered_at' => null, 'ended_at' => null, 'end_reason' => 'timeout', 'ended_by_user_id' => null]);
        $old = $this->callSession($other, $girl, ['created_at' => now()->subDays(45)]);
        $this->loginAs('operations-admin');

        $this->get('/admin/calls')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Calls/Index')
            ->has('calls.data', 3)
            ->where('summary.statuses.ended', 2)
            ->where('summary.statuses.missed', 1)
            ->where('summary.billedMinutes', 6)
            ->where('summary.coinsCharged', 240)
            ->where('summary.hostEarningsPaise', 1440));
        $this->get('/admin/calls?status=missed')->assertInertia(fn (Assert $page) => $page->has('calls.data', 1)->where('calls.data.0.id', $missed->id));
        $this->get('/admin/calls?type=audio')->assertInertia(fn (Assert $page) => $page->has('calls.data', 1)->where('calls.data.0.id', $missed->id));
        $this->get('/admin/calls?mode=random')->assertInertia(fn (Assert $page) => $page->has('calls.data', 1)->where('calls.data.0.id', $missed->id));
        $this->get('/admin/calls?search=Zed')->assertInertia(fn (Assert $page) => $page->has('calls.data', 1)->where('calls.data.0.id', $old->id));
        // A numeric search matches the call id and either participant's user id (here call 3 is also the caller user 3).
        $this->get('/admin/calls?search='.$other->id)->assertInertia(fn (Assert $page) => $page->has('calls.data', 1)->where('calls.data.0.id', $old->id));
        $this->get('/admin/calls?from='.now()->subDays(7)->toDateString().'&to='.now()->toDateString())->assertInertia(fn (Assert $page) => $page->has('calls.data', 2));
        $this->get('/admin/calls?status=bogus')->assertSessionHasErrors('status');
        $this->get('/admin/calls?type=bogus')->assertSessionHasErrors('type');
        $this->assertStringNotContainsString('9111111111', $this->get('/admin/calls')->getContent());
    }

    public function test_detail_shows_participants_billing_snapshot_timeline_and_gates_the_ledger(): void
    {
        $boy = $this->member('Boy One', '+919111111111');
        $girl = $this->member('Girl One', '+919222222222');
        $call = $this->callSession($boy, $girl);
        $this->ledgerEntry($boy, 'coins', 'debit', 40, 'call_minute', (string) $call->id);
        $this->ledgerEntry($girl, 'earnings', 'credit', 240, 'call_minute_earning', (string) $call->id);
        $this->ledgerEntry($girl, 'earnings', 'credit', 240, 'call_minute_earning', '999999');

        $this->loginAs('operations-admin');
        $this->get('/admin/calls/'.$call->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Calls/Show')
            ->where('call.type', 'video')
            ->where('call.rateCoinsPerMinute', 40)
            ->where('call.billedMinutes', 3)
            ->where('call.coinsCharged', 120)
            ->where('call.hostEarningsPaise', 720)
            ->where('call.commissionPercentage', '30.00')
            ->where('call.coinValueInr', '0.200000')
            ->where('call.endReason', 'hangup')
            ->where('call.endedBy', 'Caller')
            ->where('call.durationSeconds', 190)
            ->where('participants.caller.name', 'Boy One')
            ->where('participants.callee.name', 'Girl One')
            ->where('participants.caller.phone', fn ($phone) => str_ends_with((string) $phone, '1111') && ! str_contains((string) $phone, '9111'))
            ->has('timeline', 3)
            ->where('ledger', null));

        $this->post('/admin/logout');
        $this->loginAs('finance-manager');
        $this->get('/admin/calls/'.$call->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('ledger', 2)
            ->where('ledger.0.referenceType', 'call_minute'));
    }

    public function test_detail_of_a_call_with_a_removed_participant_still_renders(): void
    {
        $boy = $this->member('Boy One');
        $girl = $this->member('Girl One', '+919222222222');
        $call = $this->callSession($boy, $girl);
        $boy->delete();
        $this->loginAs('operations-admin');

        $this->get('/admin/calls/'.$call->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('participants.caller', null)
            ->where('participants.callee.name', 'Girl One'));
        $this->get('/admin/calls')->assertOk()->assertInertia(fn (Assert $page) => $page->where('calls.data.0.callerName', null));
    }
}
