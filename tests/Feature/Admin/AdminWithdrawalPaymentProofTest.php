<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\WithdrawalPaymentProof;
use App\Models\WithdrawalRequest;
use App\Services\Admin\AdminMfaService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\Support\PayoutAccountFixture;
use Tests\TestCase;

final class AdminWithdrawalPaymentProofTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_a_proof_is_stored_privately_without_metadata_and_audited_without_a_path(): void
    {
        $withdrawal = $this->withdrawal('approved');
        $admin = $this->loginAs('finance-manager');

        $jpeg = UploadedFile::fake()->image('receipt.jpg', 40, 30)->getContent();
        $exif = "Exif\0\0GPSSECRETLOCATION";
        $withExif = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
        $this->upload($withdrawal, UploadedFile::fake()->createWithContent('receipt.jpg', $withExif))->assertSessionHasNoErrors()->assertRedirect();

        $proof = WithdrawalPaymentProof::query()->sole();
        $this->assertStringStartsWith('withdrawal-payment-proofs/'.$withdrawal->id.'/', $proof->path);
        Storage::disk('local')->assertExists($proof->path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertStringNotContainsString('GPSSECRETLOCATION', Storage::disk('local')->get($proof->path));
        $this->assertSame([$admin->id, 'image/jpeg', 40, 30, hash('sha256', $withExif)], [$proof->uploaded_by_admin_id, $proof->mime, $proof->width, $proof->height, $proof->original_sha256]);
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertArrayNotHasKey('path', $proof->toArray());

        $log = AdminAuditLog::query()->where('action', 'withdrawals.payment_proof_uploaded')->sole();
        $this->assertSame('Bank receipt.', $log->reason);
        $this->assertStringNotContainsString('withdrawal-payment-proofs', (string) json_encode($log->toArray()));
    }

    /** @return array<string, array{string, string}> */
    public static function refusedFiles(): array
    {
        return [
            'svg' => ['x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
            'gif' => ['x.gif', 'gif'],
            'pdf' => ['x.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF"],
            'php renamed to jpg' => ['x.jpg', '<?php system($_GET["c"]); ?>'],
            'empty file' => ['x.jpg', ''],
            'png named jpg' => ['x.jpg', 'png'],
            'png named php' => ['x.php', 'png'],
            'too large' => ['x.png', 'large'],
            'too wide' => ['x.png', 'wide'],
        ];
    }

    #[DataProvider('refusedFiles')]
    public function test_anything_but_a_matching_jpeg_png_or_webp_is_refused(string $name, string $content): void
    {
        $withdrawal = $this->withdrawal('approved');
        $this->loginAs('finance-manager');
        $file = match ($content) {
            'gif' => UploadedFile::fake()->image($name, 10, 10),
            'png' => UploadedFile::fake()->createWithContent($name, UploadedFile::fake()->image('a.png', 10, 10)->getContent()),
            'large' => UploadedFile::fake()->createWithContent($name, UploadedFile::fake()->image('a.png', 10, 10)->getContent().str_repeat('0', 5121 * 1024)),
            'wide' => UploadedFile::fake()->image($name, 8001, 2),
            default => UploadedFile::fake()->createWithContent($name, $content),
        };

        $this->upload($withdrawal, $file)->assertSessionHasErrors('proof');

        $this->assertSame(0, WithdrawalPaymentProof::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('withdrawal-payment-proofs'));
    }

    public function test_a_note_is_required_and_the_withdrawal_must_be_approved(): void
    {
        $pending = $this->withdrawal('pending');
        $approved = $this->withdrawal('approved');
        $this->loginAs('finance-manager');

        $this->upload($approved, $this->image(), '')->assertSessionHasErrors('note');
        $this->upload($pending, $this->image())->assertSessionHasErrors('proof');
        $this->assertSame(0, WithdrawalPaymentProof::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('withdrawal-payment-proofs'));
    }

    public function test_five_proofs_at_most_and_a_file_of_another_withdrawal_is_refused(): void
    {
        $first = $this->withdrawal('approved');
        $second = $this->withdrawal('approved');
        $this->loginAs('finance-manager');
        $this->withoutMiddleware(ThrottleRequests::class);
        $file = $this->image(11);

        $this->upload($first, $file)->assertSessionHasNoErrors();
        $this->upload($second, $file)->assertSessionHasErrors('proof');
        foreach ([12, 13, 14, 15] as $width) {
            $this->upload($first, $this->image($width))->assertSessionHasNoErrors();
        }
        $this->upload($first, $this->image(16))->assertSessionHasErrors('proof');
        $this->assertSame(5, WithdrawalPaymentProof::query()->count());
        $this->assertCount(5, Storage::disk('local')->allFiles('withdrawal-payment-proofs'));
    }

    public function test_view_and_download_are_private_audited_and_scoped_to_their_withdrawal(): void
    {
        $withdrawal = $this->withdrawal('approved');
        $other = $this->withdrawal('approved');
        $this->loginAs('finance-manager');
        $this->upload($withdrawal, $this->image())->assertSessionHasNoErrors();
        $proof = WithdrawalPaymentProof::query()->sole();
        $base = '/admin/withdrawals/'.$withdrawal->id.'/payment-proofs/'.$proof->id;

        $view = $this->get($base)->assertOk();
        $this->assertSame('image/png', $view->headers->get('Content-Type'));
        $this->assertSame('inline; filename="withdrawal-'.$withdrawal->id.'-proof-'.$proof->id.'.png"', $view->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $view->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $view->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $view->headers->get('Cache-Control'));
        $this->assertSame("default-src 'none'; sandbox", $view->headers->get('Content-Security-Policy'));
        $this->assertStringStartsWith('attachment;', (string) $this->get($base.'/download')->assertOk()->headers->get('Content-Disposition'));

        $this->get('/admin/withdrawals/'.$other->id.'/payment-proofs/'.$proof->id)->assertNotFound();
        $this->get('/admin/withdrawals/'.$other->id.'/payment-proofs/'.$proof->id.'/download')->assertNotFound();
        $logs = AdminAuditLog::query()->where('action', 'withdrawals.payment_proof_viewed')->get();
        $this->assertCount(2, $logs);
        $this->assertStringNotContainsString('withdrawal-payment-proofs', (string) json_encode($logs->toArray()));
    }

    public function test_only_an_approver_reaches_the_proofs(): void
    {
        $withdrawal = $this->withdrawal('approved');
        $proof = $this->paymentProof($withdrawal);
        $base = '/admin/withdrawals/'.$withdrawal->id.'/payment-proofs';

        $this->post($base, ['proof' => $this->image(), 'note' => 'x'])->assertRedirect('/admin/login');
        $this->get($base.'/'.$proof->id)->assertRedirect('/admin/login');

        // A member or host signed in to the app is not an administrator.
        $host = User::query()->findOrFail($withdrawal->user_id);
        $token = $host->createToken('app')->plainTextToken;
        $this->withToken($token)->get($base.'/'.$proof->id)->assertRedirect('/admin/login');
        $this->actingAs($host)->get($base.'/'.$proof->id.'/download')->assertRedirect('/admin/login');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $this->loginWithPermissions(['withdrawals.review']);
        $this->post($base, ['proof' => $this->image(), 'note' => 'x'])->assertForbidden();
        $this->get($base.'/'.$proof->id)->assertForbidden();
        $this->get($base.'/'.$proof->id.'/download')->assertForbidden();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $proof->id, 'settlement_reference' => 'UTRNOPERM01', 'reason' => 'x'])->assertForbidden();
        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('withdrawal.paymentProofs.0.id', $proof->id)->missing('withdrawal.paymentProofs.0.viewUrl')->missing('withdrawal.paymentProofs.0.downloadUrl'));
        $this->assertSame(1, WithdrawalPaymentProof::query()->count());
    }

    public function test_an_approver_without_the_execute_permission_cannot_record_the_payout(): void
    {
        $withdrawal = $this->withdrawal('approved');
        $proof = $this->paymentProof($withdrawal);
        $base = '/admin/withdrawals/'.$withdrawal->id.'/payment-proofs';
        $this->loginWithPermissions(['withdrawals.review', 'withdrawals.approve']);

        $this->post($base, ['proof' => $this->image(), 'note' => 'x'])->assertForbidden();
        $this->get($base.'/'.$proof->id)->assertForbidden();
        $this->get($base.'/'.$proof->id.'/download')->assertForbidden();
        foreach (['completed', 'failed'] as $status) {
            $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => $status, 'payment_proof_id' => $proof->id, 'settlement_reference' => 'UTRNOEXEC01', 'reason' => 'x'])->assertForbidden();
        }
        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('can.approve', true)->where('can.execute', false)
            ->missing('withdrawal.paymentProofs.0.viewUrl')->missing('withdrawal.paymentProofs.0.downloadUrl'));
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertSame(1, WithdrawalPaymentProof::query()->count());
    }

    public function test_the_execute_permission_is_enough_to_record_the_payout_without_approve(): void
    {
        $withdrawal = $this->withdrawal('approved');
        $base = '/admin/withdrawals/'.$withdrawal->id.'/payment-proofs';
        $this->loginWithPermissions(['withdrawals.review', 'withdrawals.execute']);

        $this->upload($withdrawal, $this->image())->assertSessionHasNoErrors();
        $proof = $withdrawal->paymentProofs()->sole();
        $this->get($base.'/'.$proof->id)->assertOk();
        $this->get($base.'/'.$proof->id.'/download')->assertOk();
        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('can.approve', false)->where('can.execute', true)->has('withdrawal.paymentProofs.0.viewUrl'));
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $proof->id, 'settlement_reference' => 'UTREXEC0001', 'reason' => 'Transferred.'])
            ->assertSessionHasNoErrors();
        $this->assertSame('completed', $withdrawal->fresh()->status);
    }

    public function test_the_routes_need_a_recent_mfa_check_and_csrf_protection(): void
    {
        foreach (['store', 'show', 'download'] as $name) {
            $middleware = Route::getRoutes()->getByName('admin.withdrawals.payment-proofs.'.$name)->gatherMiddleware();
            // The `web` group carries the CSRF check.
            $this->assertContains('web', $middleware);
            $this->assertContains('admin.mfa.recent', $middleware);
            $this->assertContains('admin.permission:withdrawals.execute', $middleware);
        }

        config(['admin.mfa.enforced' => true]);
        $withdrawal = $this->withdrawal('approved');
        $proof = $this->paymentProof($withdrawal);
        $admin = AdminUser::query()->create(['name' => 'Stale', 'email' => 'stale@example.test', 'password' => Hash::make('correct-horse-battery-1'), 'is_active' => true]);
        $admin->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()->subDay()])->save();
        $role = AdminRole::query()->create(['slug' => 'stale-approver', 'name' => 'Custom']);
        $role->permissions()->attach(AdminPermission::query()->whereIn('slug', ['withdrawals.review', 'withdrawals.execute'])->pluck('id')->all());
        $admin->roles()->attach($role->id);
        $admin = $admin->fresh();
        $this->actingAsAdmin($admin)->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => time() - 3600,
            AdminMfaService::SESSION_EPOCH => AdminMfaService::epochOf($admin),
            AdminMfaService::SESSION_LOGIN_EPOCH => AdminMfaService::epochOf($admin),
        ]);

        $response = $this->get('/admin/withdrawals/'.$withdrawal->id.'/payment-proofs/'.$proof->id);
        $response->assertRedirect();
        $this->assertStringContainsString('/admin/mfa/confirm', (string) $response->headers->get('Location'));
        $this->assertStringContainsString('/admin/mfa/confirm', (string) $this->upload($withdrawal, $this->image())->headers->get('Location'));
        $this->assertSame(1, WithdrawalPaymentProof::query()->count());
    }

    public function test_marking_paid_needs_a_proof_of_this_withdrawal_and_happens_once(): void
    {
        $withdrawal = $this->withdrawal('approved');
        $other = $this->withdrawal('approved');
        $foreign = $this->paymentProof($other);
        $this->loginAs('finance-manager');
        $paid = ['status' => 'completed', 'settlement_reference' => 'UTRPROOF001', 'reason' => 'Transferred.'];
        $url = '/admin/withdrawals/'.$withdrawal->id.'/settlement';

        $this->patch($url, $paid)->assertSessionHasErrors(['payment_proof_id' => 'Upload the payment proof before marking this payout paid.']);
        $this->patch($url, $paid + ['payment_proof_id' => $foreign->id])->assertSessionHasErrors(['payment_proof_id' => 'Upload the payment proof before marking this payout paid.']);
        $this->assertSame('approved', $withdrawal->fresh()->status);

        $this->upload($withdrawal, $this->image())->assertSessionHasNoErrors();
        $proof = $withdrawal->paymentProofs()->sole();
        $this->patch($url, $paid + ['payment_proof_id' => $proof->id])->assertSessionHasNoErrors();
        $this->assertSame(['completed', $proof->id], [$withdrawal->fresh()->status, $withdrawal->fresh()->payment_proof_id]);
        $this->patch($url, ['settlement_reference' => 'UTRPROOF002'] + $paid + ['payment_proof_id' => $proof->id])->assertSessionHasErrors('status');
        $this->upload($withdrawal, $this->image(22))->assertSessionHasErrors('proof');

        $log = AdminAuditLog::query()->where('action', 'withdrawals.paid')->sole();
        $this->assertSame($proof->id, $log->after_values['payment_proof_id']);
        $this->assertSame(50_000, $log->after_values['net_payable_minor']);
        $this->assertSame(0, $log->after_values['service_fee_minor']);

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('withdrawal.grossMinor', 50_000)->where('withdrawal.netPayableMinor', 50_000)->where('withdrawal.feeRecorded', false)
            ->where('withdrawal.serviceFeeBps', 0)->where('withdrawal.serviceFeeMinor', 0)->where('withdrawal.handlingChargeMinor', 0)
            ->where('withdrawal.hostName', User::query()->findOrFail($withdrawal->user_id)->name)
            ->where('withdrawal.hasPaymentProof', true)->where('withdrawal.paymentProofId', $proof->id)
            ->where('withdrawal.paymentProofs.0.note', 'Bank receipt.')
            ->where('withdrawal.paymentProofs.0.isSettlementProof', true)->where('withdrawal.paymentProofs.0.mime', 'image/png')
            ->where('withdrawal.paymentProofs.0.viewUrl', '/admin/withdrawals/'.$withdrawal->id.'/payment-proofs/'.$proof->id)
            ->where('withdrawal.paymentProofs.0.downloadUrl', '/admin/withdrawals/'.$withdrawal->id.'/payment-proofs/'.$proof->id.'/download'));
        $this->get('/admin/withdrawals?status=completed')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('withdrawals.data.0.hasPaymentProof', true)->where('withdrawals.data.0.netPayableMinor', 50_000)->where('withdrawals.data.0.grossMinor', 50_000));
    }

    private function upload(WithdrawalRequest $withdrawal, UploadedFile $file, string $note = 'Bank receipt.'): TestResponse
    {
        return $this->post('/admin/withdrawals/'.$withdrawal->id.'/payment-proofs', ['proof' => $file, 'note' => $note]);
    }

    /** A different width gives different bytes. */
    private function image(int $width = 20): UploadedFile
    {
        return UploadedFile::fake()->image('receipt.png', $width, 20);
    }

    private function withdrawal(string $status): WithdrawalRequest
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $account = PayoutAccountFixture::verifiedFor($host->id);
        $withdrawal = new WithdrawalRequest;
        $withdrawal->forceFill([
            'request_reference' => (string) Str::uuid(), 'user_id' => $host->id, 'amount_minor' => 50_000, 'currency' => 'INR',
            'status' => $status, 'requested_at' => now(), 'payout_account_id' => $account,
        ])->save();

        return $withdrawal->fresh();
    }
}
