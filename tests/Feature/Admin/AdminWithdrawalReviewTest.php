<?php

namespace Tests\Feature\Admin;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\WithdrawalPayoutDetails;
use App\Models\WithdrawalRequest;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\AdminDemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminWithdrawalReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_finance_manager_can_review_once_with_reason_and_audit_without_payout(): void
    {
        $admin = $this->loginAs('finance-manager');
        $withdrawal = $this->makeWithdrawal();
        $this->makePayoutDetails($withdrawal);

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', [
            'status' => 'approved',
            'reason' => 'Eligibility reviewed against current approved evidence.',
        ])->assertRedirect();

        $this->assertDatabaseHas('withdrawal_requests', ['id' => $withdrawal->id, 'status' => 'approved', 'reviewed_by_admin_id' => $admin->id]);
        $this->assertDatabaseHas('withdrawal_status_histories', ['withdrawal_request_id' => $withdrawal->id, 'from_status' => 'pending', 'to_status' => 'approved']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'withdrawals.approved', 'subject_id' => (string) $withdrawal->id]);
        $this->assertFalse(Schema::hasTable('payout_transactions'));

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', [
            'status' => 'rejected',
            'reason' => 'Attempt to make a second conflicting decision.',
        ])->assertSessionHasErrors('status');
        $this->assertDatabaseCount('withdrawal_status_histories', 1);
    }

    public function test_review_requires_reason_and_permissions_are_enforced(): void
    {
        $withdrawal = $this->makeWithdrawal();
        $this->loginAs('customer-support');
        $this->get('/admin/withdrawals')->assertForbidden();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved'])->assertForbidden();

        $this->post('/admin/logout');
        $moderator = $this->loginAs('finance-manager');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'rejected', 'reason' => 'short'])->assertSessionHasErrors('reason');
        $this->assertDatabaseHas('withdrawal_requests', ['id' => $withdrawal->id, 'status' => 'pending']);
        $this->assertSame(1, AdminUser::query()->whereKey($moderator->id)->count());
    }

    public function test_selected_payout_details_are_loaded_only_for_approvers_and_audited_without_account_data(): void
    {
        $withdrawal = $this->makeWithdrawal();
        WithdrawalPayoutDetails::query()->create([
            'withdrawal_request_id' => $withdrawal->id,
            'account_holder_name' => 'Demo Holder',
            'bank_name' => 'Demo Bank',
            'account_number' => '000000000051',
            'ifsc_code' => 'DEMO0000051',
            'is_demo' => true,
        ]);

        $approver = $this->loginAs('finance-manager');
        $this->get('/admin/withdrawals/'.$withdrawal->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Withdrawals/Show')
                ->missing('withdrawal.payoutDetails'));

        $response = $this->get('/admin/withdrawals/'.$withdrawal->id.'/payout-details')
            ->assertOk()
            ->assertJsonPath('payoutDetails.accountHolderName', 'Demo Holder')
            ->assertJsonPath('payoutDetails.bankName', 'Demo Bank')
            ->assertJsonPath('payoutDetails.accountNumber', '000000000051')
            ->assertJsonPath('payoutDetails.ifscCode', 'DEMO0000051')
            ->assertJsonPath('payoutDetails.isDemo', true);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $approver->id,
            'action' => 'withdrawals.payout_details_viewed',
            'subject_id' => (string) $withdrawal->id,
            'after_values' => null,
        ]);
        $this->assertDatabaseMissing('admin_audit_logs', ['reason' => '000000000051']);

        $role = AdminRole::query()->create(['name' => 'Withdrawal Reviewer', 'slug' => 'withdrawal-review-only']);
        $role->permissions()->attach(AdminPermission::query()->whereIn('slug', ['dashboard.view', 'withdrawals.review'])->pluck('id'));
        $reviewer = AdminUser::query()->create([
            'name' => 'Withdrawal Reviewer',
            'email' => 'review-only@withdrawal.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
            'is_active' => true,
        ]);
        $reviewer->roles()->attach($role->id);
        $this->post('/admin/logout');
        $this->post('/admin/login', ['email' => $reviewer->email, 'password' => 'correct-horse-battery-staple']);
        $this->get('/admin/withdrawals/'.$withdrawal->id.'/payout-details')->assertForbidden();
    }

    public function test_approver_can_approve_a_withdrawal_without_payout_details(): void
    {
        $withdrawal = $this->makeWithdrawal();
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id.'/payout-details')->assertNotFound();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', [
            'status' => 'approved',
            'reason' => 'Approve request although payout details are unavailable.',
        ])->assertRedirect();
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    public function test_demo_withdrawals_have_encrypted_synthetic_payout_details_and_seeding_is_idempotent(): void
    {
        $this->seed(AdminDemoDataSeeder::class);

        $details = WithdrawalPayoutDetails::query()->firstOrFail();
        $storedDetails = DB::table('withdrawal_payout_details')->where('id', $details->id)->first();

        $this->assertSame(51, WithdrawalPayoutDetails::query()->count());
        $this->assertTrue($details->is_demo);
        $this->assertMatchesRegularExpression('/^\d{12}$/', $details->account_number);
        $this->assertNotSame($details->account_holder_name, $storedDetails->account_holder_name);
        $this->assertNotSame($details->bank_name, $storedDetails->bank_name);
        $this->assertNotSame($details->account_number, $storedDetails->account_number);
        $this->assertNotSame($details->ifsc_code, $storedDetails->ifsc_code);
        $this->assertFalse($details->update(['account_number' => '999999999999']));

        $this->seed(AdminDemoDataSeeder::class);
        $this->assertSame(51, WithdrawalPayoutDetails::query()->count());
    }

    public function test_withdrawal_list_uses_allowlisted_filters_and_truthful_summary(): void
    {
        $this->loginAs('finance-manager');
        $pending = $this->makeWithdrawal(amountMinor: 50_000);
        $approved = $this->makeWithdrawal(amountMinor: 25_000);
        $approved->forceFill(['status' => 'approved'])->save();

        $this->get('/admin/withdrawals?status=pending&sort=requested_at&direction=desc')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Withdrawals/Index')->has('withdrawals.data', 1)->where('withdrawals.data.0.id', $pending->id));

        $this->get('/admin/withdrawals?sort=amount_minor desc;drop table users')
            ->assertSessionHasErrors('sort');
    }

    private function makeWithdrawal(int $amountMinor = 50_000): WithdrawalRequest
    {
        $id = DB::table('withdrawal_requests')->insertGetId([
            'request_reference' => (string) Str::uuid(),
            'user_id' => User::factory()->create()->id,
            'amount_minor' => $amountMinor,
            'currency' => 'INR',
            'status' => 'pending',
            'requested_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return WithdrawalRequest::query()->findOrFail($id);
    }

    private function makePayoutDetails(WithdrawalRequest $withdrawal): WithdrawalPayoutDetails
    {
        return WithdrawalPayoutDetails::query()->create([
            'withdrawal_request_id' => $withdrawal->id,
            'account_holder_name' => 'Demo Holder',
            'bank_name' => 'Demo Bank',
            'account_number' => '000000000051',
            'ifsc_code' => 'DEMO0000051',
            'is_demo' => true,
        ]);
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Finance Operator',
            'email' => $roleSlug.'@withdrawal.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
