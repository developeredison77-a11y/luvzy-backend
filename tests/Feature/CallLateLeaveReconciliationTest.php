<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use App\Services\Admin\FinanceUsageMetricsService;
use App\Services\Admin\PlatformEarningsService;
use App\Services\Calls\CallService;
use App\Services\HostEarningsService;
use App\Services\Wallet\HostEarningsCreditService;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class CallLateLeaveReconciliationTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    public function test_delayed_leave_refunds_unstarted_minute_once_even_after_call_ended(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $left = $call->answered_at->addSeconds(59);
        $this->travel(59)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->travel(6)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $service = app(CallService::class);
        $service->handleProviderLeave($call->channel_name, $girl->id, CallService::LEAVE_NORMAL, $left);
        $service->handleProviderLeave($call->channel_name, $girl->id, CallService::LEAVE_NORMAL, $left);
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(40, $call->fresh()->coins_charged);
        $this->assertSame(240, $call->fresh()->host_earnings_paise);
        $this->assertSame(460, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(1, DB::table('call_minute_reversals')->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute_reversal')->count());
        $this->actingAs($boy)->getJson('/api/v1/wallet/transactions')->assertOk()
            ->assertJsonPath('data.0.type', 'refund')
            ->assertJsonPath('data.0.description', 'Call minute refund')
            ->assertJsonPath('data.0.coins', 40);
        $this->actingAs($girl)->getJson('/api/v1/host/earnings/transactions?type=video')->assertOk()
            ->assertJsonPath('data.data.0.host_earnings', -240)
            ->assertJsonPath('data.data.0.refund_or_reversal_adjustment', -240)
            ->assertJsonPath('data.outstanding_receivable_paise', 0);
        $this->assertSame(240, app(HostEarningsService::class)->interactionPaise($girl));
        $usage = app(FinanceUsageMetricsService::class)->ledgerUsage(null, null);
        $this->assertSame(40, $usage['coinsConsumedByCalls']);
        $this->assertSame(240, $usage['hostEarningsFromCallsPaise']);
        $platform = app(PlatformEarningsService::class)->summary(null, null);
        $this->assertSame(800, $platform['totalPaise']);
        $this->assertSame(240, $platform['hostPaise']);
    }

    public function test_delayed_leave_reconciles_a_call_which_is_still_ongoing(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $left = $call->answered_at->addSeconds(59);
        $this->travel(59)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->travel(6)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->assertSame(2, $call->fresh()->billed_minutes);
        app(CallService::class)->handleProviderLeave($call->channel_name, $girl->id, CallService::LEAVE_NORMAL, $left);
        $this->assertSame('ended', $call->fresh()->status);
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(460, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
    }

    public function test_spent_host_earnings_become_a_receivable_collected_from_later_credits(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $left = $call->answered_at->addSeconds(59);
        $this->travel(59)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->travel(6)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->earningsWallet($girl), 480, 'test:spent', 'test', '1', 'Synthetic spent earnings');
        app(CallService::class)->handleProviderLeave($call->channel_name, $girl->id, CallService::LEAVE_NORMAL, $left);
        $this->assertSame(0, $this->earningsBalance($girl));
        $this->assertSame(240, (int) DB::table('call_minute_reversals')->value('receivable_paise'));
        $this->actingAs($girl)->getJson('/api/v1/host/earnings/transactions?type=call')->assertOk()
            ->assertJsonPath('data.outstanding_receivable_paise', 240);
        app(HostEarningsCreditService::class)->credit($girl, 300, 'test:new-earning', 'chat_extension_earning', '1', 'Synthetic new earning');
        $this->assertSame(60, $this->earningsBalance($girl));
        $this->assertSame(240, (int) DB::table('call_minute_reversals')->value('recovered_paise'));
        $this->actingAs($girl)->getJson('/api/v1/host/earnings/transactions?type=call')->assertOk()
            ->assertJsonPath('data.outstanding_receivable_paise', 0)
            ->assertJsonPath('data.data.0.host_earnings', -240);
    }

    public function test_reserved_host_earnings_block_approval_and_are_recovered_if_reservation_released(): void
    {
        Queue::fake();
        $this->seed(AdminAccessSeeder::class);
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $left = $call->answered_at->addSeconds(59);
        $this->travel(59)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->travel(6)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $reference = '00000000-0000-4000-8000-000000000001';
        $id = DB::table('withdrawal_requests')->insertGetId([
            'request_reference' => $reference, 'user_id' => $girl->id, 'amount_minor' => 480,
            'currency' => 'INR', 'status' => 'pending', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->earningsWallet($girl), 480, 'withdrawal:'.$reference.':reserve', 'withdrawal_reservation', $reference, 'Synthetic reservation');
        app(CallService::class)->handleProviderLeave($call->channel_name, $girl->id, CallService::LEAVE_NORMAL, $left);
        $this->assertSame(240, (int) DB::table('call_minute_reversals')->value('receivable_paise'));

        $admin = AdminUser::query()->create(['name' => 'Finance', 'email' => 'audit-finance@example.test', 'password' => Hash::make('synthetic-password')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'synthetic-password'])->assertRedirect();
        $this->patch('/admin/withdrawals/'.$id.'/status', ['status' => 'approved', 'reason' => 'Review completed for synthetic withdrawal.'])->assertRedirect()->assertSessionHasErrors('status');
        $this->assertSame('pending', WithdrawalRequest::query()->findOrFail($id)->status);
        $this->patch('/admin/withdrawals/'.$id.'/status', ['status' => 'rejected', 'reason' => 'Release the synthetic reserved withdrawal.'])->assertRedirect();
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(240, (int) DB::table('call_minute_reversals')->value('recovered_paise'));
    }

    public function test_leave_at_start_of_second_minute_does_not_reverse_it(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(59)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->travel(6)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        app(CallService::class)->handleProviderLeave($call->channel_name, $girl->id, CallService::LEAVE_NORMAL, $call->answered_at->addSeconds(60));
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(0, DB::table('call_minute_reversals')->count());
    }
}
