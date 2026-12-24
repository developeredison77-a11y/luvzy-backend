<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Admin\CallSessionReportService;
use App\Services\Calls\CallBillingService;
use App\Services\HostEarningsService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** How the member wallet, host earnings, admin call detail and earnings totals present a short call refund (10 s grace). */
final class CallShortCallRefundConsumersTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        config(['agora.heartbeat_stale' => 100000]);
    }

    /** @return array{0:User,1:User,2:CallSession} a video call hung up by the caller 5 seconds after it was answered */
    private function shortCall(): array
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(5)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->assertSame(0, $call->fresh()->billed_minutes);

        return [$boy, $girl, $call->fresh()];
    }

    public function test_the_caller_wallet_lists_the_refund_as_a_refund_with_its_own_label(): void
    {
        [$boy] = $this->shortCall();

        $rows = $this->actingAs($boy)->getJson('/api/v1/wallet/transactions')->assertOk()->json('data');

        $this->assertSame('refund', $rows[0]['type']);
        $this->assertSame('Refund: short call', $rows[0]['description']);
        $this->assertSame(40, $rows[0]['coins']);
        $this->assertSame('call', $rows[1]['type']);
        $this->assertSame(1000, $this->coinBalance($boy));
    }

    public function test_the_host_earnings_list_shows_the_recovery_as_a_negative_call_adjustment(): void
    {
        [, $girl, $call] = $this->shortCall();

        foreach (['/api/v1/host/earnings/transactions?type=video', '/api/v1/host/earnings/transactions?type=call', '/api/v1/host/earnings/transactions'] as $url) {
            $first = $this->actingAs($girl)->getJson($url)->assertOk()->json('data.data.0');
            $this->assertSame(-240, $first['host_earnings'], $url);
            $this->assertSame(-240, $first['refund_or_reversal_adjustment'], $url);
            $this->assertSame("call:{$call->id}:minute:1", $first['interaction_reference'], $url);
            $this->assertSame('video', $first['type'], $url);
        }
        $this->assertSame(0, $this->earningsBalance($girl));
    }

    public function test_host_interaction_earnings_net_to_zero(): void
    {
        [, $girl] = $this->shortCall();

        $this->assertSame(0, app(HostEarningsService::class)->interactionPaise($girl));
        $this->actingAs($girl)->getJson('/api/v1/host/earnings/overview')->assertOk()->assertJsonPath('data.lifetime_earnings', '0.00');
    }

    public function test_the_admin_call_ledger_lists_both_grace_entries(): void
    {
        [, , $call] = $this->shortCall();
        $this->seed(AdminAccessSeeder::class);
        $admin = AdminUser::query()->create(['name' => 'Finance', 'email' => 'grace@finance.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $admin = $admin->fresh();

        $ledger = collect(app(CallSessionReportService::class)->detail($call, $admin)['ledger']);

        $this->assertSame(
            ['call_minute', 'call_minute_earning', CallBillingService::GRACE_REFUND, CallBillingService::GRACE_EARNING_RECOVERY],
            $ledger->pluck('referenceType')->all(),
        );
        $this->assertSame(
            ['Refund of call minute 1: call ended within 10 seconds.', 'Recovery of call minute 1: call ended within 10 seconds.'],
            $ledger->slice(2)->pluck('reason')->values()->all(),
        );
    }

    public function test_the_caller_can_still_rate_a_refunded_short_call(): void
    {
        [$boy, , $call] = $this->shortCall();

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data.call.rating', ['can_rate' => true]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 4])->assertCreated()
            ->assertJsonPath('data.rating', ['can_rate' => false, 'stars' => 4, 'skipped' => false]);
    }
}
