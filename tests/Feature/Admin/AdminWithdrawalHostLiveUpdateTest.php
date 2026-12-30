<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Events\MemberPageUpdated;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WithdrawalPaymentProof;
use App\Models\WithdrawalRequest;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\Support\PayoutAccountFixture;
use Tests\TestCase;

final class AdminWithdrawalHostLiveUpdateTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
    }

    public function test_approving_and_rejecting_refresh_the_host(): void
    {
        foreach (['approved', 'rejected'] as $status) {
            $withdrawal = $this->withdrawal('pending');
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $this->loginWithPermissions(['withdrawals.review', 'withdrawals.approve'], $status.'@finance.example.test');
            Event::fake([MemberPageUpdated::class]);

            $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => $status, 'reason' => 'Checked.'])->assertSessionHasNoErrors();

            $this->assertSame($status, $withdrawal->fresh()->status);
            $this->assertHostRefreshed((int) $withdrawal->user_id);
        }
    }

    public function test_marking_paid_and_failed_refresh_the_host(): void
    {
        $paid = $this->withdrawal('approved');
        $failed = $this->withdrawal('approved');
        $proof = $this->paymentProof($paid);
        $this->loginAs('finance-manager');

        Event::fake([MemberPageUpdated::class]);
        $this->patch('/admin/withdrawals/'.$paid->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $proof->id, 'settlement_reference' => 'UTRLIVE0001', 'reason' => 'Transferred.'])->assertSessionHasNoErrors();
        $this->assertSame('completed', $paid->fresh()->status);
        $this->assertHostRefreshed((int) $paid->user_id);

        Event::fake([MemberPageUpdated::class]);
        $this->patch('/admin/withdrawals/'.$failed->id.'/settlement', ['status' => 'failed', 'reason' => 'Bounced.'])->assertSessionHasNoErrors();
        $this->assertSame('failed', $failed->fresh()->status);
        $this->assertHostRefreshed((int) $failed->user_id);
    }

    public function test_payout_account_verify_and_unverify_refresh_the_host(): void
    {
        $withdrawal = $this->withdrawal('pending');
        $this->loginAs('finance-manager');

        foreach (['pending', 'verified'] as $status) {
            Event::fake([MemberPageUpdated::class]);
            $this->verification((int) $withdrawal->user_id, $status)->assertSessionHasNoErrors();
            $this->assertHostRefreshed((int) $withdrawal->user_id);
        }
    }

    public function test_a_refused_or_invalid_action_refreshes_nobody(): void
    {
        $approved = $this->withdrawal('approved');
        $pending = $this->withdrawal('pending');
        $settlement = '/admin/withdrawals/'.$approved->id.'/settlement';
        $paid = ['status' => 'completed', 'settlement_reference' => 'UTRLIVE0002', 'reason' => 'Transferred.'];
        $this->loginAs('finance-manager');
        Event::fake([MemberPageUpdated::class]);

        // No proof, no reason, and a verification the account already has.
        $this->patch($settlement, $paid)->assertSessionHasErrors(['payment_proof_id' => 'Upload the payment proof before marking this payout paid.']);
        $this->patch('/admin/withdrawals/'.$pending->id.'/status', ['status' => 'approved', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->verification((int) $pending->user_id, 'verified')->assertSessionHasErrors('verification_status');

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->loginWithPermissions(['withdrawals.review', 'withdrawals.approve']);
        $this->patch($settlement, $paid)->assertForbidden();

        $this->assertSame(['approved', 'pending'], [$approved->fresh()->status, $pending->fresh()->status]);
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_each_action_refreshes_only_the_withdrawals_host(): void
    {
        $withdrawal = $this->withdrawal('pending');
        $this->withdrawal('pending');
        $this->loginAs('finance-manager');
        Event::fake([MemberPageUpdated::class]);

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'rejected', 'reason' => 'Checked.'])->assertSessionHasNoErrors();

        // The status notification broadcasts too: every event must still be for this host only.
        Event::assertNotDispatched(MemberPageUpdated::class, static fn (MemberPageUpdated $event): bool => $event->userId !== (int) $withdrawal->user_id);
        $this->assertHostRefreshed((int) $withdrawal->user_id);
    }

    public function test_without_the_execute_permission_no_proof_is_stored_nothing_is_paid_and_nobody_is_refreshed(): void
    {
        $approved = $this->withdrawal('approved');
        $proof = $this->paymentProof($approved);
        $this->loginWithPermissions(['withdrawals.review', 'withdrawals.approve']);
        Event::fake([MemberPageUpdated::class]);

        $this->post('/admin/withdrawals/'.$approved->id.'/payment-proofs', ['proof' => UploadedFile::fake()->image('receipt.png', 10, 10), 'note' => 'Bank receipt.'])->assertForbidden();
        $this->patch('/admin/withdrawals/'.$approved->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $proof->id, 'settlement_reference' => 'UTRLIVE0003', 'reason' => 'Transferred.'])->assertForbidden();

        $this->assertSame('approved', $approved->fresh()->status);
        $this->assertSame(1, $approved->paymentProofs()->count());
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_a_refused_proof_upload_stores_nothing_and_refreshes_nobody(): void
    {
        Storage::fake('local');
        $pending = $this->withdrawal('pending');
        $approved = $this->withdrawal('approved');
        $this->loginAs('finance-manager');
        Event::fake([MemberPageUpdated::class]);
        $png = UploadedFile::fake()->image('a.png', 10, 10)->getContent();

        foreach ([
            [$pending, UploadedFile::fake()->createWithContent('receipt.png', $png)],
            [$approved, UploadedFile::fake()->image('receipt.gif', 10, 10)],
            [$approved, UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\n%%EOF")],
            [$approved, UploadedFile::fake()->createWithContent('receipt.png', $png.str_repeat('0', 5120 * 1024))],
        ] as [$withdrawal, $file]) {
            $this->post('/admin/withdrawals/'.$withdrawal->id.'/payment-proofs', ['proof' => $file, 'note' => 'Bank receipt.'])->assertSessionHasErrors('proof');
        }

        $this->assertSame(0, WithdrawalPaymentProof::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('withdrawal-payment-proofs'));
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_a_broadcast_failure_does_not_fail_the_admin_action(): void
    {
        $withdrawal = $this->withdrawal('pending');
        $this->loginAs('finance-manager');
        Exceptions::fake();
        Event::listen(MemberPageUpdated::class, static fn () => throw new RuntimeException('Broadcast down.'));

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'rejected', 'reason' => 'Checked.'])
            ->assertRedirect()->assertSessionHas('success');

        $this->assertSame('rejected', $withdrawal->fresh()->status);
        Exceptions::assertReported(RuntimeException::class);
    }

    private function assertHostRefreshed(int $hostId): void
    {
        Event::assertDispatched(MemberPageUpdated::class, static fn (MemberPageUpdated $event): bool => $event->userId === $hostId
            && $event->resources === ['earnings', 'wallet', 'home', 'notifications']);
    }

    private function verification(int $hostId, string $status): TestResponse
    {
        return $this->patch('/admin/users/'.$hostId.'/payout-account/verification', [
            'verification_status' => $status,
            'reason' => 'Bank statement checked.',
            'expected_updated_at' => HostPayoutAccount::query()->where('user_id', $hostId)->sole()->updated_at->toISOString(),
        ]);
    }

    private function withdrawal(string $status): WithdrawalRequest
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $withdrawal = new WithdrawalRequest;
        $withdrawal->forceFill([
            'request_reference' => (string) Str::uuid(), 'user_id' => $host->id, 'amount_minor' => 50_000, 'currency' => 'INR',
            'status' => $status, 'requested_at' => now(), 'payout_account_id' => PayoutAccountFixture::verifiedFor($host->id),
        ])->save();

        return $withdrawal->fresh();
    }
}
