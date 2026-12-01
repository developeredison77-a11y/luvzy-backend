<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserReport;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/**
 * Independent QA: adversarial payments, safety/account and admin-permission checks through HTTP only.
 * Calls are covered in QaAdversarialCallsTest.
 */
final class QaAdversarialTest extends TestCase
{
    use AdminFinanceFixtures {
        member as private adminMember;
    }
    use RefreshDatabase;

    private const KEY_SECRET = 'qa_key_secret_value';

    private const WEBHOOK_SECRET = 'qa_webhook_secret_value';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureRazorpay();
    }

    // ================================================================== payments

    public function test_verify_with_valid_signature_for_order_a_posted_to_order_b_is_rejected_and_credits_nothing(): void
    {
        $user = $this->buyer();
        $a = $this->purchaseRow($user, 'qa-key-a', 'order_A');
        $b = $this->purchaseRow($user, 'qa-key-b', 'order_B');
        Http::fake();

        $this->actingAs($user)->postJson("/api/v1/wallet/orders/{$b->id}/verify", $this->verifyPayload('order_A', 'pay_A'))
            ->assertUnprocessable()->assertJsonValidationErrors('razorpay_order_id');

        Http::assertNothingSent();
        $this->assertSame(0, $this->balance($user));
        $this->assertSame('created', $a->fresh()->status);
        $this->assertSame('created', $b->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_verify_for_an_order_the_user_does_not_own_is_404_and_never_reaches_razorpay(): void
    {
        $owner = $this->buyer();
        $intruder = $this->buyer();
        $purchase = $this->purchaseRow($owner, 'qa-key-own', 'order_OWN');
        Http::fake(['*' => Http::response($this->payment('captured', 'order_OWN'))]);

        $this->actingAs($intruder)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", $this->verifyPayload('order_OWN', 'pay_X'))->assertNotFound();
        $this->actingAs($intruder)->getJson("/api/v1/wallet/orders/{$purchase->id}")->assertNotFound();
        $this->actingAs($intruder)->postJson("/api/v1/wallet/orders/{$purchase->id}/failure", ['reason' => 'failed'])->assertNotFound();

        Http::assertNothingSent();
        $this->assertSame(0, $this->balance($owner));
        $this->assertSame(0, $this->balance($intruder));
        $this->assertSame('created', $purchase->fresh()->status);
    }

    public function test_verify_with_a_forged_signature_is_422_and_does_not_credit(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'qa-key-forge', 'order_F');
        Http::fake();

        $payload = ['razorpay_order_id' => 'order_F', 'razorpay_payment_id' => 'pay_F', 'razorpay_signature' => hash_hmac('sha256', 'order_F|pay_F', 'attacker-secret')];
        $this->actingAs($user)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", $payload)->assertUnprocessable()->assertJsonValidationErrors('razorpay_signature');
        $this->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", [...$payload, 'razorpay_signature' => ''])->assertUnprocessable();

        Http::assertNothingSent();
        $this->assertSame(0, $this->balance($user));
    }

    public function test_verify_where_razorpay_reports_a_different_amount_does_not_credit(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'qa-key-amt', 'order_AMT');
        Http::fake(['*' => Http::response([...$this->payment('captured', 'order_AMT'), 'amount' => 100])]);

        $this->actingAs($user)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", $this->verifyPayload('order_AMT', 'pay_OK1'))
            ->assertUnprocessable();

        $this->assertSame(0, $this->balance($user));
        $this->assertSame('created', $purchase->fresh()->status);
    }

    public function test_webhook_order_paid_for_an_unknown_order_is_acknowledged_without_crediting(): void
    {
        $user = $this->buyer();
        $this->purchaseRow($user, 'qa-key-known', 'order_KNOWN');

        $body = json_encode(['event' => 'order.paid', 'payload' => ['payment' => ['entity' => ['id' => 'pay_Z', 'order_id' => 'order_NOPE', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']]]], JSON_THROW_ON_ERROR);
        $this->webhook($body, 'evt_unknown')->assertOk()->assertJsonPath('status', 'accepted');

        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame('unknown_order', PaymentWebhookEvent::query()->where('event_id', 'evt_unknown')->value('result'));
    }

    public function test_webhook_with_amount_or_currency_mismatch_does_not_credit(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'qa-key-mm', 'order_MM');

        $this->webhook($this->capturedBody('order_MM', 1), 'evt_mm_amount')->assertOk();
        $this->webhook($this->capturedBody('order_MM', 2000, 'USD'), 'evt_mm_currency')->assertOk();

        $this->assertSame(0, $this->balance($user));
        $this->assertSame('created', $purchase->fresh()->status);
        $this->assertSame('mismatch', PaymentWebhookEvent::query()->where('event_id', 'evt_mm_amount')->value('result'));
        $this->assertSame('mismatch', PaymentWebhookEvent::query()->where('event_id', 'evt_mm_currency')->value('result'));
    }

    public function test_webhook_requires_a_valid_signature_and_never_trusts_an_empty_secret(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'qa-key-sig', 'order_SIG');
        $body = $this->capturedBody('order_SIG');

        $this->webhook($body, 'evt_bad', hash_hmac('sha256', $body, 'wrong'))->assertStatus(400);
        $this->webhook($body, 'evt_none', '')->assertStatus(400);
        $this->webhook($body.' ', 'evt_tampered', hash_hmac('sha256', $body, self::WEBHOOK_SECRET))->assertStatus(400);
        $this->assertSame(0, $this->balance($user));

        // A deployment with no webhook secret must reject even a body signed with the empty key.
        config(['services.razorpay.webhook_secret' => '']);
        $this->webhook($body, 'evt_empty', hash_hmac('sha256', $body, ''))->assertStatus(400);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame('created', $purchase->fresh()->status);
        $this->assertSame(0, PaymentWebhookEvent::query()->count());

        // Correctly signed but not JSON.
        config(['services.razorpay.webhook_secret' => self::WEBHOOK_SECRET]);
        $this->webhook('not-json', 'evt_garbage')->assertStatus(400);
    }

    public function test_refund_replayed_with_a_new_event_id_but_the_same_refund_id_claws_back_only_once(): void
    {
        [$user, $purchase] = $this->paidPurchase();

        $this->webhook($this->refundBody('rfnd_1', 1000), 'evt_r1')->assertOk();
        $afterFirst = $this->balance($user);
        $this->assertSame(55, $afterFirst);

        // A byte-identical body under a new id is deduplicated at record time; a different body for the same refund id reaches the handler.
        $this->webhook($this->refundBody('rfnd_1', 1001), 'evt_r1_again_new_id')->assertOk();
        $this->webhook($this->refundBody('rfnd_1', 1000), 'evt_r1')->assertOk(); // same event id as well

        $this->assertSame(55, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->count());
        $fresh = $purchase->fresh();
        $this->assertSame(1000, $fresh->refunded_minor);
        $this->assertSame(55, $fresh->coins_clawed_back);
        $this->assertSame('partially_refunded', $fresh->status);
        $this->assertSame('duplicate_refund', PaymentWebhookEvent::query()->where('event_id', 'evt_r1_again_new_id')->value('result'));
    }

    public function test_refund_larger_than_the_amount_is_capped_and_never_claws_back_more_than_the_purchased_coins(): void
    {
        [$user, $purchase] = $this->paidPurchase();
        $this->fund($user, 500); // balance 610: any over-clawback would be visible

        $this->webhook($this->refundBody('rfnd_big', 999_999), 'evt_big')->assertOk();
        $this->assertSame(500, $this->balance($user));
        $fresh = $purchase->fresh();
        $this->assertSame(2000, $fresh->refunded_minor);
        $this->assertSame(110, $fresh->coins_clawed_back);
        $this->assertSame('refunded', $fresh->status);

        // A further refund event on a fully refunded purchase must not debit again.
        $this->webhook($this->refundBody('rfnd_more', 500), 'evt_more')->assertOk();
        $this->assertSame(500, $this->balance($user));
        $this->assertSame(2000, $purchase->fresh()->refunded_minor);
    }

    public function test_refund_after_the_coins_were_spent_records_a_shortfall_and_never_goes_negative(): void
    {
        [$user, $purchase] = $this->paidPurchase();
        WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->update(['balance_units' => 10]);

        $this->webhook($this->refundBody('rfnd_short', 2000), 'evt_short')->assertOk();

        $this->assertSame(0, $this->balance($user));
        $fresh = $purchase->fresh();
        $this->assertSame(10, $fresh->coins_clawed_back);
        $this->assertSame(100, $fresh->clawback_shortfall);
    }

    public function test_verify_after_a_refund_does_not_credit_again(): void
    {
        [$user, $purchase] = $this->paidPurchase();
        $this->webhook($this->refundBody('rfnd_full', 2000), 'evt_full')->assertOk();
        $this->assertSame(0, $this->balance($user));
        $this->assertSame('refunded', $purchase->fresh()->status);
        Http::fake(['*' => Http::response($this->payment('captured', 'order_PAID'))]);

        $this->actingAs($user)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", $this->verifyPayload('order_PAID', 'pay_OK1'))
            ->assertOk()->assertJsonPath('data.order.status', 'refunded')->assertJsonPath('data.wallet.balance', 0);
        // A replayed captured webhook after the refund must not re-credit either.
        $this->webhook($this->capturedBody('order_PAID'), 'evt_recapture')->assertOk();
        $this->postJson("/api/v1/wallet/orders/{$purchase->id}/failure", ['reason' => 'failed'])->assertOk()->assertJsonPath('data.order.status', 'refunded');

        $this->assertSame(0, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
        Http::assertNothingSent();
    }

    public function test_a_failed_payment_event_never_downgrades_a_credited_purchase(): void
    {
        [$user, $purchase] = $this->paidPurchase();
        $body = json_encode(['event' => 'payment.failed', 'payload' => ['payment' => ['entity' => ['id' => 'pay_OK1', 'order_id' => 'order_PAID', 'status' => 'failed']]]], JSON_THROW_ON_ERROR);

        $this->webhook($body, 'evt_failed_late')->assertOk();

        $this->assertSame('paid', $purchase->fresh()->status);
        $this->assertSame(110, $this->balance($user));
    }

    public function test_order_creation_rejects_or_ignores_tampered_coins_and_amount_in_the_body(): void
    {
        $user = $this->buyer();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_T1', 'amount' => 2000, 'currency' => 'INR'])]);

        // Pricing fields the server owns are rejected outright (stricter than "ignored") and nothing is created.
        foreach (['coins' => 999999, 'amount' => 1, 'price' => 1] as $field => $value) {
            $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'qa-tamper-'.$field.'-01', $field => $value])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        Http::assertNothingSent();
        $this->assertSame(0, CoinPurchase::query()->count());

        // Other unknown keys are ignored: the purchase is priced from the server-side package only.
        $this->postJson('/api/v1/wallet/orders', [
            'package_id' => $package->id, 'idempotency_key' => 'qa-tamper-000001',
            'total_coins' => 999999, 'bonus_coins' => 999999, 'amount_minor' => 1, 'price_minor' => 1, 'currency' => 'USD', 'user_id' => 1, 'status' => 'paid',
        ])->assertCreated()->assertJsonPath('data.order.coins', 110)->assertJsonPath('data.order.amount_minor', 2000)->assertJsonPath('data.order.currency', 'INR')
            ->assertJsonPath('data.order.status', 'created');

        Http::assertSent(fn ($request): bool => $request['amount'] === 2000 && $request['currency'] === 'INR');
        $this->assertDatabaseHas('coin_purchases', ['user_id' => $user->id, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR', 'status' => 'created']);
        $this->assertSame(0, $this->balance($user));
    }

    public function test_order_creation_rejects_inactive_unknown_expired_and_zero_priced_packages_and_reused_key_for_another_package(): void
    {
        $user = $this->buyer();
        $inactive = $this->package(['code' => 'OFF', 'is_active' => false]);
        $expired = $this->package(['code' => 'OLD', 'available_until' => now()->subDay()->toDateString()]);
        $free = $this->package(['code' => 'FREE', 'price_minor' => 0]);
        $good = $this->package(['code' => 'GOOD']);
        $other = $this->package(['code' => 'OTHER']);
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_G', 'amount' => 2000, 'currency' => 'INR'])]);

        foreach ([$inactive->id, $expired->id, $free->id, 999999] as $i => $id) {
            $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $id, 'idempotency_key' => 'qa-bad-pkg-0000'.$i])
                ->assertUnprocessable()->assertJsonValidationErrors('package_id');
        }
        Http::assertNothingSent();

        $this->postJson('/api/v1/wallet/orders', ['package_id' => $good->id, 'idempotency_key' => 'qa-reuse-0000001'])->assertCreated();
        $this->postJson('/api/v1/wallet/orders', ['package_id' => $other->id, 'idempotency_key' => 'qa-reuse-0000001'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    }

    public function test_gateway_returning_a_mismatched_order_amount_fails_the_order_with_502(): void
    {
        $user = $this->buyer();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_X', 'amount' => 1, 'currency' => 'INR'])]);

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'qa-gw-mismatch-01'])->assertStatus(502);

        $this->assertDatabaseHas('coin_purchases', ['user_id' => $user->id, 'status' => 'failed', 'provider_order_id' => null]);
    }

    public function test_payment_endpoints_report_503_when_payments_are_disabled_and_nothing_is_simulated(): void
    {
        $user = $this->buyer();
        $package = $this->package();
        $purchase = $this->purchaseRow($user, 'qa-key-dis', 'order_DIS');
        config(['services.razorpay' => ['key_id' => '', 'key_secret' => '', 'webhook_secret' => '', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5]]);
        // The local demo checkout is on by default in tests; "payments disabled" means it is off too.
        config(['services.coin_purchases.dummy_enabled' => false]);
        Http::fake();

        $this->actingAs($user)->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('data.payments.enabled', false)->assertJsonPath('data.payments.mode', null);
        $this->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'qa-disabled-0001'])->assertStatus(503);
        $this->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", $this->verifyPayload('order_DIS', 'pay_D'))->assertStatus(503);
        $this->webhook($this->capturedBody('order_DIS'), 'evt_disabled')->assertStatus(400);

        Http::assertNothingSent();
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(1, CoinPurchase::query()->count());
    }

    public function test_transactions_and_orders_never_include_another_users_rows(): void
    {
        [$alice, $alicePurchase] = $this->paidPurchase();
        $bob = $this->buyer();
        $bobPurchase = $this->purchaseRow($bob, 'qa-bob-purchase', 'order_BOB');
        $this->webhook($this->capturedBody('order_BOB', 2000, 'INR', 'pay_BOB'), 'evt_bob')->assertOk();
        $this->assertSame(110, $this->balance($bob));
        $bobEntryIds = WalletLedgerEntry::query()->whereIn('wallet_account_id', WalletAccount::query()->where('user_id', $bob->id)->pluck('id'))->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertNotEmpty($bobEntryIds);

        $response = $this->actingAs($alice)->getJson('/api/v1/wallet/transactions?per_page=50')->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertCount(1, $ids);
        $this->assertSame([], array_intersect($ids, $bobEntryIds));
        $orders = collect($this->getJson('/api/v1/wallet/orders?per_page=50')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$alicePurchase->id], $orders);
        $this->assertNotContains($bobPurchase->id, $orders);
    }

    public function test_wallet_endpoints_require_authentication_and_an_active_member(): void
    {
        $this->getJson('/api/v1/wallet')->assertUnauthorized();
        $this->postJson('/api/v1/wallet/orders', [])->assertUnauthorized();
        $suspended = $this->buyer(['status' => 'suspended']);
        $this->actingAs($suspended)->getJson('/api/v1/wallet')->assertUnauthorized();
        $this->actingAs($suspended)->postJson('/api/v1/wallet/orders', [])->assertUnauthorized();
    }

    // ================================================================== safety

    public function test_reporting_yourself_or_a_missing_user_is_a_validation_error_and_creates_nothing(): void
    {
        $me = $this->buyer();

        $this->actingAs($me)->postJson('/api/v1/safety/reports', ['user_id' => $me->id, 'category' => 'spam'])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson('/api/v1/safety/reports', ['user_id' => 987654, 'category' => 'spam'])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson('/api/v1/safety/reports', ['user_id' => $this->buyer()->id, 'category' => 'not-a-category'])->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->postJson('/api/v1/safety/reports', ['user_id' => $this->buyer()->id, 'category' => 'spam', 'details' => str_repeat('a', 1001)])->assertUnprocessable()->assertJsonValidationErrors('details');

        $this->assertSame(0, UserReport::query()->count());
        $this->assertSame(0, UserInteraction::query()->count());
    }

    public function test_report_details_are_stored_stripped_of_html_and_trimmed_and_block_is_applied_even_for_a_duplicate(): void
    {
        $me = $this->buyer();
        $target = $this->buyer();

        $this->actingAs($me)->postJson('/api/v1/safety/reports', [
            'user_id' => $target->id, 'category' => 'harassment', 'details' => '  <script>alert(1)</script><b>rude</b> <img src=x onerror=alert(2)> text  ',
        ])->assertCreated()->assertJsonPath('duplicate', false)->assertJsonPath('blocked', false);
        $stored = (string) UserReport::query()->value('description');
        $this->assertStringNotContainsString('<', $stored);
        $this->assertStringNotContainsString('>', $stored);
        $this->assertSame($stored, trim($stored));
        $this->assertStringContainsString('rude', $stored);

        $this->postJson('/api/v1/safety/reports', ['user_id' => $target->id, 'category' => 'harassment', 'details' => 'ignored', 'block' => true])
            ->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('blocked', true);
        $this->assertSame(1, UserReport::query()->count());
        $this->assertSame($stored, (string) UserReport::query()->value('description'));
        $this->assertTrue(UserInteraction::query()->where(['user_id' => $me->id, 'target_user_id' => $target->id, 'type' => 'block'])->exists());

        // Repeating with block again must not create a second block row.
        $this->postJson('/api/v1/safety/reports', ['user_id' => $target->id, 'category' => 'harassment', 'block' => true])->assertOk();
        $this->assertSame(1, UserInteraction::query()->where('type', 'block')->count());
    }

    public function test_reports_are_throttled_after_ten_per_hour(): void
    {
        $me = $this->buyer();
        $this->actingAs($me);
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/safety/reports', ['user_id' => $this->buyer()->id, 'category' => 'spam'])->assertCreated();
        }
        $this->postJson('/api/v1/safety/reports', ['user_id' => $this->buyer()->id, 'category' => 'spam'])->assertStatus(429);
    }

    public function test_a_member_can_unblock_a_user_who_is_now_suspended_and_unblocking_is_idempotent_and_scoped_to_the_caller(): void
    {
        $me = $this->buyer();
        $other = $this->buyer();
        $target = $this->buyer();
        UserInteraction::query()->create(['user_id' => $me->id, 'target_user_id' => $target->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $me->id, 'target_user_id' => $target->id, 'type' => 'follow']);
        UserInteraction::query()->create(['user_id' => $other->id, 'target_user_id' => $target->id, 'type' => 'block']);
        $target->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($me)->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'block', 'active' => false])->assertOk();
        $this->assertFalse(UserInteraction::query()->where(['user_id' => $me->id, 'target_user_id' => $target->id, 'type' => 'block'])->exists());

        UserInteraction::query()->create(['user_id' => $me->id, 'target_user_id' => $target->id, 'type' => 'block']);
        $this->deleteJson("/api/v1/safety/blocked/{$target->id}")->assertOk()->assertJsonPath('active', false);
        $this->deleteJson("/api/v1/safety/blocked/{$target->id}")->assertOk()->assertJsonPath('active', false);
        $this->deleteJson('/api/v1/safety/blocked/999999')->assertOk();

        $this->assertTrue(UserInteraction::query()->where(['user_id' => $me->id, 'target_user_id' => $target->id, 'type' => 'follow'])->exists());
        $this->assertTrue(UserInteraction::query()->where(['user_id' => $other->id, 'target_user_id' => $target->id, 'type' => 'block'])->exists());
    }

    public function test_blocking_a_suspended_user_is_not_allowed_but_blocking_yourself_is_404(): void
    {
        $me = $this->buyer();
        $suspended = $this->buyer(['status' => 'suspended']);

        $this->actingAs($me)->putJson("/api/v1/home/interactions/{$me->id}", ['type' => 'block', 'active' => true])->assertNotFound();
        $this->putJson("/api/v1/home/interactions/{$suspended->id}", ['type' => 'block', 'active' => true])->assertNotFound();
        $this->assertSame(0, UserInteraction::query()->count());
    }

    // ================================================================== account deletion

    public function test_account_deletion_with_a_ringing_or_ongoing_call_is_refused_and_changes_nothing(): void
    {
        foreach ([CallSession::STATUS_RINGING, CallSession::STATUS_ONGOING] as $status) {
            $member = $this->buyer();
            $peer = $this->buyer();
            $this->rawCall($member, $peer, $status);

            $this->actingAs($member)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertUnprocessable()->assertJsonValidationErrors('account');
            $this->assertSame('active', $member->fresh()->status, "status after refused deletion ({$status})");
        }
    }

    public function test_account_deletion_with_a_pending_withdrawal_is_refused_for_every_reserved_status(): void
    {
        foreach (['pending', 'under_review', 'approved', 'processing'] as $status) {
            $member = $this->buyer();
            DB::table('withdrawal_requests')->insert([
                'request_reference' => (string) Str::uuid(), 'user_id' => $member->id, 'amount_minor' => 50_000, 'currency' => 'INR',
                'status' => $status, 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            $this->actingAs($member)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertUnprocessable()->assertJsonValidationErrors('account');
            $this->assertSame('active', $member->fresh()->status, "status after refused deletion ({$status})");
        }
    }

    public function test_successful_deletion_revokes_the_bearer_token_so_reuse_is_401_and_the_second_deletion_is_not_possible(): void
    {
        $member = $this->buyer();
        $token = $member->createToken('qa')->plainTextToken;
        $other = $member->createToken('qa-other')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE', 'reason' => '<b>moving</b> on'])->assertOk();
        $this->assertSame('suspended', $member->fresh()->status);
        $this->assertSame(0, $member->tokens()->count());
        $this->assertStringNotContainsString('<', (string) DB::table('user_status_histories')->where('user_id', $member->id)->value('reason'));

        foreach ([$token, $other] as $reused) {
            $this->app['auth']->forgetGuards();
            $this->withToken($reused)->getJson('/api/v1/wallet')->assertUnauthorized();
            $this->app['auth']->forgetGuards();
            $this->withToken($reused)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertUnauthorized();
        }
        $this->assertSame(1, DB::table('user_status_histories')->where('user_id', $member->id)->count());
    }

    // ================================================================== admin

    public function test_admin_payments_and_calls_pages_are_forbidden_without_permission_and_refund_needs_the_refund_permission(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $buyer = $this->adminMember();
        $purchase = $this->purchase($buyer);
        $call = $this->callSession($buyer, $this->adminMember('Host', '+919000000009'));
        Http::fake();

        $this->get('/admin/payments')->assertRedirect(); // guests are sent to sign-in
        $this->loginWithPermissions(['calls.view'], 'calls-only@qa.example.test');
        $this->get('/admin/payments')->assertForbidden();
        $this->get('/admin/payments/'.$purchase->id)->assertForbidden();
        $this->post('/admin/payments/'.$purchase->id.'/refunds', ['amount' => 100, 'reason' => 'Because of a reason', 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->get('/admin/calls')->assertOk();
        $this->get('/admin/calls/'.$call->id)->assertOk();

        $this->post('/admin/logout');
        $this->loginWithPermissions(['payments.view'], 'pay-only@qa.example.test');
        $this->get('/admin/calls')->assertForbidden();
        $this->get('/admin/calls/'.$call->id)->assertForbidden();
        $this->get('/admin/payments')->assertOk();
        $this->post('/admin/payments/'.$purchase->id.'/refunds', ['amount' => 100, 'reason' => 'Because of a reason', 'idempotency_key' => (string) Str::uuid()])->assertForbidden();

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchase_refunds', 0);
        $this->assertSame('paid', $purchase->fresh()->status);
    }

    // ================================================================== helpers

    private function buyer(array $attributes = []): User
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true, ...$attributes])->save();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user->fresh();
    }

    private function rawCall(User $caller, User $callee, string $status): CallSession
    {
        return CallSession::query()->create([
            'caller_id' => $caller->id, 'callee_id' => $callee->id, 'type' => 'audio', 'mode' => 'direct', 'status' => $status,
            'channel_name' => 'ch_'.Str::random(20), 'idempotency_key' => Str::random(20),
            'ring_expires_at' => now()->addSeconds(45), 'answered_at' => $status === 'ongoing' ? now() : null,
            'caller_last_seen_at' => now(), 'callee_last_seen_at' => now(),
        ]);
    }

    private function configureRazorpay(): void
    {
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => self::WEBHOOK_SECRET,
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
    }

    private function package(array $attributes = []): CoinPackage
    {
        static $n = 0;
        $n++;

        return CoinPackage::query()->create([
            'code' => 'QA'.$n, 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => $n, 'promotional_label' => null,
            ...$attributes,
        ]);
    }

    private function purchaseRow(User $user, string $key, ?string $orderId): CoinPurchase
    {
        $package = $this->package();

        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => $key, 'provider' => 'razorpay', 'provider_order_id' => $orderId, 'status' => 'created',
        ]);
    }

    /** @return array{0: User, 1: CoinPurchase} A purchase credited through a signed webhook (order_PAID / pay_OK1). */
    private function paidPurchase(): array
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'qa-paid-'.Str::random(8), 'order_PAID');
        $this->webhook($this->capturedBody('order_PAID'), 'evt_seed_'.Str::random(6))->assertOk();
        $this->assertSame(110, $this->balance($user));

        return [$user, $purchase->fresh()];
    }

    private function fund(User $user, int $coins): void
    {
        WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->increment('balance_units', $coins);
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    /** @return array<string, string> */
    private function verifyPayload(string $orderId, string $paymentId): array
    {
        return [
            'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => hash_hmac('sha256', $orderId.'|'.$paymentId, self::KEY_SECRET),
        ];
    }

    /** @return array<string, mixed> */
    private function payment(string $status, string $orderId): array
    {
        return ['id' => 'pay_OK1', 'order_id' => $orderId, 'amount' => 2000, 'currency' => 'INR', 'status' => $status];
    }

    private function capturedBody(string $orderId, int $amount = 2000, string $currency = 'INR', string $paymentId = 'pay_OK1'): string
    {
        return json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => $paymentId, 'order_id' => $orderId, 'amount' => $amount, 'currency' => $currency, 'status' => 'captured',
        ]]]], JSON_THROW_ON_ERROR);
    }

    private function refundBody(string $refundId, int $amount): string
    {
        return json_encode(['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => 'pay_OK1', 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed']],
            'payment' => ['entity' => ['id' => 'pay_OK1', 'order_id' => 'order_PAID', 'amount' => 2000, 'currency' => 'INR', 'status' => 'refunded']],
        ]], JSON_THROW_ON_ERROR);
    }

    private function webhook(string $body, string $eventId, ?string $signature = null): TestResponse
    {
        return $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
            'HTTP_X_RAZORPAY_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
        ], $body);
    }
}
