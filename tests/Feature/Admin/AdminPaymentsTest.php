<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Payments\RazorpayWebhookProcessor;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

final class AdminPaymentsTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'test_key_secret_value', 'webhook_secret' => 'test_webhook_secret_value',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
    }

    public function test_seeder_adds_payment_permissions_idempotently_and_assigns_them_sensibly(): void
    {
        $this->seed(AdminAccessSeeder::class);

        $this->assertSame(1, AdminPermission::query()->where('slug', 'payments.view')->count());
        $this->assertSame(1, AdminPermission::query()->where('slug', 'payments.refund')->count());
        $roles = fn (string $slug): array => AdminRole::query()->where('slug', $slug)->firstOrFail()->permissions()->pluck('slug')->all();
        $this->assertContains('payments.refund', $roles('super-admin'));
        $this->assertContains('payments.view', $roles('finance-manager'));
        $this->assertContains('payments.refund', $roles('finance-manager'));
        $this->assertContains('calls.view', $roles('finance-manager'));
        $this->assertNotContains('payments.view', $roles('customer-support'));
        $this->assertNotContains('payments.view', $roles('operations-admin'));
    }

    public function test_payment_routes_are_forbidden_without_permission(): void
    {
        $purchase = $this->purchase($this->member());
        $this->loginAs('customer-support');

        $this->get('/admin/payments')->assertForbidden();
        $this->get('/admin/payments/'.$purchase->id)->assertForbidden();
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload())->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_viewer_without_refund_permission_cannot_refund(): void
    {
        $purchase = $this->purchase($this->member());
        $this->loginWithPermissions(['payments.view']);
        Http::fake();

        $this->get('/admin/payments/'.$purchase->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.refund', false));
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload())->assertForbidden();
        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchase_refunds', 0);
    }

    public function test_list_filters_search_pagination_and_masks_phone_numbers(): void
    {
        $asha = $this->member('Asha Member', '+919876543210');
        $ravi = $this->member('Ravi Buyer', '+919000011111');
        $paid = $this->purchase($asha, ['provider_order_id' => 'order_ALPHA', 'provider_payment_id' => 'pay_ALPHA']);
        $failed = $this->purchase($ravi, ['status' => CoinPurchase::FAILED, 'provider_order_id' => 'order_BETA', 'provider_payment_id' => null, 'paid_at' => null]);
        $old = $this->purchase($asha, ['provider_order_id' => 'order_OLD', 'provider_payment_id' => 'pay_OLD']);
        $old->forceFill(['created_at' => now()->subDays(40)])->save();
        $this->loginAs('finance-manager');

        $this->get('/admin/payments')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Payments/Index')
            ->has('purchases.data', 3)
            ->where('summary.grossMinor', 4000)
            ->where('purchases.data.1.phone', fn ($phone) => $phone !== null && ! str_contains((string) $phone, '98765') && str_ends_with((string) $phone, '3210')));
        $response = $this->get('/admin/payments');
        $this->assertStringNotContainsString('9876543210', $response->getContent());

        $this->get('/admin/payments?status=failed')->assertInertia(fn (Assert $page) => $page->has('purchases.data', 1)->where('purchases.data.0.id', $failed->id));
        $this->get('/admin/payments?search=order_ALPHA')->assertInertia(fn (Assert $page) => $page->has('purchases.data', 1)->where('purchases.data.0.id', $paid->id));
        $this->get('/admin/payments?search=pay_ALPHA')->assertInertia(fn (Assert $page) => $page->has('purchases.data', 1)->where('purchases.data.0.id', $paid->id));
        $this->get('/admin/payments?search=Ravi')->assertInertia(fn (Assert $page) => $page->has('purchases.data', 1)->where('purchases.data.0.id', $failed->id));
        $this->get('/admin/payments?from='.now()->subDays(7)->toDateString().'&to='.now()->toDateString())->assertInertia(fn (Assert $page) => $page->has('purchases.data', 2));
        $this->get('/admin/payments?per_page=10&sort=amount_minor&direction=asc')->assertOk();
        $this->get('/admin/payments?status=bogus')->assertSessionHasErrors('status');
        $this->get('/admin/payments?from='.now()->toDateString().'&to='.now()->subDay()->toDateString())->assertSessionHasErrors('to');
    }

    public function test_phone_search_requires_the_contact_permission(): void
    {
        $asha = $this->member('Asha Member', '+919876543210');
        $this->purchase($asha);

        $this->loginAs('finance-manager');
        $this->get('/admin/payments?search=9876543210')->assertInertia(fn (Assert $page) => $page->has('purchases.data', 0));

        $this->post('/admin/logout');
        $this->loginAs('super-admin');
        $this->get('/admin/payments?search=9876543210')->assertInertia(fn (Assert $page) => $page->has('purchases.data', 1));
    }

    public function test_detail_shows_snapshot_ledger_webhook_timeline_and_refundable_amount_without_secrets(): void
    {
        $purchase = $this->purchase($this->member(), ['provider_order_id' => 'order_DETAIL', 'provider_payment_id' => 'pay_DETAIL']);
        PaymentWebhookEvent::query()->create(['provider' => 'razorpay', 'event_id' => 'evt_1', 'event_type' => 'payment.captured', 'payload' => ['event' => 'payment.captured', 'payment' => ['id' => 'pay_DETAIL', 'order_id' => 'order_DETAIL', 'amount' => 2000]]])
            ->forceFill(['processed_at' => now(), 'result' => 'credited'])->save();
        PaymentWebhookEvent::query()->create(['provider' => 'razorpay', 'event_id' => 'evt_other', 'event_type' => 'payment.captured', 'payload' => ['event' => 'payment.captured', 'payment' => ['id' => 'pay_OTHER', 'order_id' => 'order_OTHER']]]);
        $this->loginAs('finance-manager');

        $response = $this->get('/admin/payments/'.$purchase->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Payments/Show')
            ->where('purchase.package.name', 'Starter')
            ->where('purchase.package.totalCoins', 110)
            ->where('purchase.amountMinor', 2000)
            ->where('purchase.refundableMinor', 2000)
            ->where('purchase.orderId', 'order_DETAIL')
            ->where('purchase.phone', fn ($phone) => str_ends_with((string) $phone, '3210') && ! str_contains((string) $phone, '98765'))
            ->has('ledger', 1)
            ->where('ledger.0.referenceType', 'coin_purchase')
            ->has('timeline', 3)
            ->where('refundPendingWebhook', false)
            ->where('can.refund', true));

        $content = $response->getContent();
        $this->assertStringNotContainsString('test_key_secret_value', $content);
        $this->assertStringNotContainsString('test_webhook_secret_value', $content);
        $this->assertStringNotContainsString('evt_other', $content);
    }

    public function test_refund_happy_path_calls_razorpay_with_amount_and_payment_id_audits_and_waits_for_webhook(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['provider_payment_id' => 'pay_REFUND1']);
        $admin = $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_REFUND1/refund' => Http::response(['id' => 'rfnd_ONE', 'payment_id' => 'pay_REFUND1', 'amount' => 500, 'status' => 'processed'])]);
        $key = (string) Str::uuid();

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 500, 'idempotency_key' => $key]))
            ->assertRedirect()->assertSessionHas('success');

        Http::assertSentCount(1);
        // P3: the local refund row id now travels in the notes so webhooks can resolve the row (assertion extended, not weakened).
        $localRefundId = (string) CoinPurchaseRefund::query()->value('id');
        Http::assertSent(function (Request $request) use ($purchase, $admin, $localRefundId): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.razorpay.com/v1/payments/pay_REFUND1/refund'
                && $request['amount'] === 500
                && $request['notes'] === ['purchase_id' => (string) $purchase->id, 'admin_id' => (string) $admin->id, 'local_refund_id' => $localRefundId]
                && $request->hasHeader('X-Refund-Idempotency');
        });
        $refund = CoinPurchaseRefund::query()->firstOrFail();
        $this->assertSame(CoinPurchaseRefund::REQUESTED, $refund->status);
        $this->assertSame('rfnd_ONE', $refund->provider_refund_id);
        $this->assertSame($admin->id, $refund->admin_user_id);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'payments.refund_requested', 'result' => 'succeeded', 'admin_user_id' => $admin->id,
            'subject_type' => CoinPurchase::class, 'subject_id' => (string) $purchase->id,
            'reason' => 'Customer asked for a partial refund after a duplicate charge.',
        ]);

        // The refunded coins are held (taken out of the wallet) at request time so they cannot be spent meanwhile;
        // the purchase itself is only updated by the webhook.
        $this->assertSame(83, $this->coinBalance($member));
        $this->assertSame(27, $refund->fresh()->coins_held);
        $this->assertSame(0, $purchase->fresh()->refunded_minor);
        $this->get('/admin/payments/'.$purchase->id)->assertInertia(fn (Assert $page) => $page
            ->where('refundPendingWebhook', true)
            ->where('refunds.0.state', 'pending_webhook')
            ->where('purchase.refundableMinor', 1500));

        // The refund.processed webhook settles it exactly once.
        app(RazorpayWebhookProcessor::class)->process('evt_refund_1', [
            'event' => 'refund.processed',
            'payload' => ['refund' => ['entity' => ['id' => 'rfnd_ONE', 'payment_id' => 'pay_REFUND1', 'amount' => 500, 'currency' => 'INR', 'status' => 'processed']]],
        ]);
        $this->assertSame(500, $purchase->fresh()->refunded_minor);
        $this->assertSame(CoinPurchase::PARTIALLY_REFUNDED, $purchase->fresh()->status);
        $this->assertSame(27, $purchase->fresh()->coins_clawed_back);
        $this->assertSame(83, $this->coinBalance($member));
        $this->get('/admin/payments/'.$purchase->id)->assertInertia(fn (Assert $page) => $page
            ->where('refundPendingWebhook', false)
            ->where('refunds.0.state', 'processed')
            ->where('purchase.refundableMinor', 1500)
            ->has('ledger', 2));
    }

    public function test_refund_over_the_refundable_amount_is_rejected_without_calling_razorpay(): void
    {
        $purchase = $this->purchase($this->member());
        $this->loginAs('finance-manager');
        Http::fake();

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 2001]))->assertSessionHasErrors('amount');
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 0]))->assertSessionHasErrors('amount');
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => '10.5']))->assertSessionHasErrors('amount');

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchase_refunds', 0);
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'payments.refund_requested']);
    }

    public function test_only_paid_or_partially_refunded_purchases_are_refundable(): void
    {
        $member = $this->member();
        $this->loginAs('finance-manager');
        Http::fake();

        foreach ([CoinPurchase::CREATED, CoinPurchase::PROCESSING, CoinPurchase::FAILED, CoinPurchase::REFUNDED] as $status) {
            $purchase = $this->purchase($member, [
                'status' => $status, 'provider_payment_id' => $status === CoinPurchase::REFUNDED ? 'pay_FULL' : null,
                'refunded_minor' => $status === CoinPurchase::REFUNDED ? 2000 : 0, 'paid_at' => $status === CoinPurchase::REFUNDED ? now() : null,
            ]);
            $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload())->assertSessionHasErrors('amount');
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchase_refunds', 0);
    }

    public function test_partially_refunded_purchase_can_be_refunded_up_to_the_remaining_amount(): void
    {
        $purchase = $this->purchase($this->member(), ['status' => CoinPurchase::PARTIALLY_REFUNDED, 'refunded_minor' => 1500, 'provider_payment_id' => 'pay_PART']);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_PART/refund' => Http::response(['id' => 'rfnd_REST', 'amount' => 500, 'status' => 'pending'])]);

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 501]))->assertSessionHasErrors('amount');
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 500]))->assertSessionHas('success');
        Http::assertSentCount(1);
    }

    public function test_double_submit_with_the_same_key_creates_one_refund_and_one_gateway_call(): void
    {
        $purchase = $this->purchase($this->member(), ['provider_payment_id' => 'pay_DOUBLE']);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_DOUBLE/refund' => Http::response(['id' => 'rfnd_DOUBLE', 'amount' => 1000, 'status' => 'pending'])]);
        $payload = $this->refundPayload(['amount' => 1000]);

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $payload)->assertSessionHas('success');
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $payload)->assertSessionHas('error')->assertSessionMissing('success');

        Http::assertSentCount(1);
        $this->assertDatabaseCount('coin_purchase_refunds', 1);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'payments.refund_requested')->count());
    }

    public function test_pending_refund_reserves_its_amount_so_a_second_submission_cannot_exceed_the_purchase(): void
    {
        $purchase = $this->purchase($this->member(), ['provider_payment_id' => 'pay_RESERVE']);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_RESERVE/refund' => Http::sequence()
            ->push(['id' => 'rfnd_A', 'amount' => 1500, 'status' => 'pending'])
            ->push(['id' => 'rfnd_B', 'amount' => 500, 'status' => 'pending'])]);

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 1500]))->assertSessionHas('success');
        // Webhook has not arrived: 1500 is reserved, only 500 remains.
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 501]))->assertSessionHasErrors('amount');
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 500]))->assertSessionHas('success');
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 1]))->assertSessionHasErrors('amount');

        Http::assertSentCount(2);
    }

    public function test_refund_validation_requires_reason_amount_and_idempotency_key(): void
    {
        $purchase = $this->purchase($this->member());
        $this->loginAs('finance-manager');
        Http::fake();

        $this->post('/admin/payments/'.$purchase->id.'/refunds', ['amount' => 100])->assertSessionHasErrors(['reason', 'idempotency_key']);
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['reason' => '']))->assertSessionHasErrors('reason');
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['idempotency_key' => 'not-a-uuid']))->assertSessionHasErrors('idempotency_key');
        $this->post('/admin/payments/'.$purchase->id.'/refunds', ['reason' => 'A valid reason for the refund.', 'idempotency_key' => (string) Str::uuid()])->assertSessionHasErrors('amount');

        Http::assertNothingSent();
    }

    public function test_gateway_rejection_is_recorded_audited_and_releases_the_reserved_amount(): void
    {
        $purchase = $this->purchase($this->member(), ['provider_payment_id' => 'pay_REJECT']);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_REJECT/refund' => Http::response(['error' => ['code' => 'BAD_REQUEST_ERROR', 'description' => 'The refund amount is greater than the payment amount.']], 400)]);

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 500]))->assertSessionHas('error');

        $this->assertSame(CoinPurchaseRefund::FAILED, CoinPurchaseRefund::query()->firstOrFail()->status);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'payments.refund_failed', 'result' => 'failed', 'subject_id' => (string) $purchase->id]);
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'payments.refund_requested']);
        $this->get('/admin/payments/'.$purchase->id)->assertInertia(fn (Assert $page) => $page->where('purchase.refundableMinor', 2000)->where('refunds.0.state', 'failed'));
    }

    public function test_unknown_gateway_outcome_keeps_the_amount_reserved(): void
    {
        $purchase = $this->purchase($this->member(), ['provider_payment_id' => 'pay_UNKNOWN']);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_UNKNOWN/refund' => Http::response('Bad gateway', 502)]);

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 2000]))->assertSessionHas('error');

        $this->assertSame(CoinPurchaseRefund::UNKNOWN, CoinPurchaseRefund::query()->firstOrFail()->status);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'payments.refund_outcome_unknown', 'result' => 'failed']);
        $this->get('/admin/payments/'.$purchase->id)->assertInertia(fn (Assert $page) => $page->where('purchase.refundableMinor', 0)->where('refunds.0.state', 'unknown'));
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 1]))->assertSessionHasErrors('amount');
        Http::assertSentCount(1);
    }

    public function test_refund_is_blocked_when_razorpay_is_not_configured(): void
    {
        $purchase = $this->purchase($this->member());
        $this->loginAs('finance-manager');
        config(['services.razorpay.key_id' => null, 'services.razorpay.key_secret' => null]);
        Http::fake();

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload())->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchase_refunds', 0);
        $this->get('/admin/payments/'.$purchase->id)->assertInertia(fn (Assert $page) => $page->where('can.gatewayConfigured', false));
    }

    public function test_payments_audit_events_are_visible_to_payment_viewers_but_not_to_other_roles(): void
    {
        $purchase = $this->purchase($this->member(), ['provider_payment_id' => 'pay_AUDIT']);
        $admin = $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_AUDIT/refund' => Http::response(['id' => 'rfnd_AUDIT', 'amount' => 100, 'status' => 'pending'])]);
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 100]))->assertSessionHas('success');

        $this->get('/admin/audit-logs?action=payments.refund_requested')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('logs.data', 1)->where('logs.data.0.actor', $admin->name));

        $this->post('/admin/logout');
        $this->loginWithPermissions(['audit_logs.view', 'reports.review'], 'moderation-audit@finance.example.test');
        $this->get('/admin/audit-logs?action=payments.refund_requested')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('logs.data', 0));
    }

    public function test_clawback_never_overdraws_the_wallet_after_an_admin_refund(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['provider_payment_id' => 'pay_SPENT']);
        WalletAccount::query()->where('user_id', $member->id)->update(['balance_units' => 10]);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_SPENT/refund' => Http::response(['id' => 'rfnd_SPENT', 'amount' => 2000, 'status' => 'processed'])]);

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->refundPayload(['amount' => 2000]))->assertSessionHas('success');
        app(RazorpayWebhookProcessor::class)->process('evt_spent', [
            'event' => 'refund.processed',
            'payload' => ['refund' => ['entity' => ['id' => 'rfnd_SPENT', 'payment_id' => 'pay_SPENT', 'amount' => 2000]]],
        ]);

        $this->assertSame(0, $this->coinBalance($member));
        $this->get('/admin/payments/'.$purchase->id)->assertInertia(fn (Assert $page) => $page
            ->where('purchase.status', 'refunded')
            ->where('purchase.coinsClawedBack', 10)
            ->where('purchase.clawbackShortfall', 100)
            ->where('purchase.refundableMinor', 0));
    }

    /** @param array<string, mixed> $overrides */
    private function refundPayload(array $overrides = []): array
    {
        return $overrides + [
            'amount' => 500,
            'reason' => 'Customer asked for a partial refund after a duplicate charge.',
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    private function coinBalance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }
}
