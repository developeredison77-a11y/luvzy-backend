<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\WithdrawalRequest;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\WithdrawalProofFixtures;
use Tests\Support\PayoutAccountFixture;
use Tests\TestCase;

/** The optional admin note for the host on a rejection or failed payout, and the host-cancelled status in the admin views. */
final class AdminWithdrawalHostMessageTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawalProofFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->loginFinanceManager();
    }

    public function test_rejection_stores_a_trimmed_host_message_and_audits_it(): void
    {
        $withdrawal = $this->withdrawal();

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'rejected', 'reason' => 'INTERNAL fraud score 92', 'host_message' => '  Please re-check your bank name.  '])->assertRedirect();

        $fresh = $withdrawal->fresh();
        $this->assertSame('rejected', $fresh->status);
        $this->assertSame('Please re-check your bank name.', $fresh->host_message);
        $this->assertSame('INTERNAL fraud score 92', $fresh->review_reason);
        $log = DB::table('admin_audit_logs')->where('action', 'withdrawals.rejected')->where('subject_id', (string) $withdrawal->id)->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('Please re-check your bank name.', (string) $log->after_values);
    }

    public function test_blank_host_message_is_stored_as_null(): void
    {
        $withdrawal = $this->withdrawal();

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'rejected', 'reason' => 'No match.', 'host_message' => '   '])->assertRedirect();

        $this->assertNull($withdrawal->fresh()->host_message);
    }

    public function test_host_message_is_limited_to_500_characters(): void
    {
        $withdrawal = $this->withdrawal();

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'rejected', 'reason' => 'Too long.', 'host_message' => str_repeat('a', 501)])->assertSessionHasErrors('host_message');
        $this->assertSame('pending', $withdrawal->fresh()->status);

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'rejected', 'reason' => 'Just right.', 'host_message' => str_repeat('a', 500)])->assertRedirect();
        $this->assertSame(500, strlen((string) $withdrawal->fresh()->host_message));
    }

    public function test_approval_ignores_a_host_message(): void
    {
        $withdrawal = $this->withdrawal();

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Fine.', 'host_message' => 'Should not be kept.'])->assertRedirect();

        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertNull($withdrawal->fresh()->host_message);
    }

    public function test_failed_settlement_stores_the_message_and_completed_ignores_it(): void
    {
        $failed = $this->withdrawal('approved');
        $paid = $this->withdrawal('approved');

        $this->patch('/admin/withdrawals/'.$failed->id.'/settlement', ['status' => 'failed', 'reason' => 'Bounced.', 'host_message' => 'The bank rejected the transfer.'])->assertRedirect();
        $this->patch('/admin/withdrawals/'.$paid->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($paid)->id, 'settlement_reference' => 'UTR999888777', 'reason' => 'Paid.', 'host_message' => 'Should not be kept.'])->assertRedirect();

        $this->assertSame('The bank rejected the transfer.', $failed->fresh()->host_message);
        $this->assertSame('completed', $paid->fresh()->status);
        $this->assertNull($paid->fresh()->host_message);
        $log = DB::table('admin_audit_logs')->where('action', 'withdrawals.payout_failed')->where('subject_id', (string) $failed->id)->first();
        $this->assertStringContainsString('The bank rejected the transfer.', (string) $log->after_values);

        $this->patch('/admin/withdrawals/'.$this->withdrawal('approved')->id.'/settlement', ['status' => 'failed', 'reason' => 'Bounced.', 'host_message' => str_repeat('a', 501)])->assertSessionHasErrors('host_message');
    }

    public function test_show_exposes_host_message_cancelled_at_and_a_host_actor(): void
    {
        $withdrawal = $this->withdrawal();
        $withdrawal->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'host_message' => 'Hello host'])->save();
        DB::table('withdrawal_status_histories')->insert([
            'withdrawal_request_id' => $withdrawal->id, 'admin_user_id' => null, 'from_status' => 'pending', 'to_status' => 'cancelled',
            'reason' => 'Host cancelled the withdrawal request; the reserved amount was released.', 'created_at' => now(),
        ]);

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Withdrawals/Show')
            ->where('withdrawal.status', 'cancelled')
            ->where('withdrawal.hostMessage', 'Hello host')
            ->whereNot('withdrawal.cancelledAt', null)
            ->where('withdrawal.history.0.actor', 'Host'));
    }

    public function test_index_filters_by_cancelled_status(): void
    {
        $cancelled = $this->withdrawal('cancelled');
        $this->withdrawal();

        $this->get('/admin/withdrawals?status=cancelled')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Withdrawals/Index')
            ->has('withdrawals.data', 1)
            ->where('withdrawals.data.0.id', $cancelled->id)
            ->where('analytics.summary', fn ($summary) => collect($summary)->pluck('status')->contains('cancelled')));
    }

    private function withdrawal(string $status = 'pending'): WithdrawalRequest
    {
        $id = DB::table('withdrawal_requests')->insertGetId([
            'request_reference' => (string) Str::uuid(), 'user_id' => $hostId = User::factory()->create()->id, 'payout_account_id' => PayoutAccountFixture::verifiedFor($hostId), 'amount_minor' => 50_000,
            'currency' => 'INR', 'status' => $status, 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return WithdrawalRequest::query()->findOrFail($id);
    }

    private function loginFinanceManager(): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Finance Manager', 'email' => 'host-message@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
