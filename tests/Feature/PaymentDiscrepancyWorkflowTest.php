<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CoinPurchase;
use App\Models\PaymentDiscrepancy;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\AdminMfaService;
use App\Services\Payments\PaymentRepairService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/**
 * Recoverable payment discrepancies: the audit keeps its findings, an admin reviews them, and the one controlled repair
 * credits at most once. Purchases are 2000 paise / 110 coins. No real Razorpay (Http::fake).
 */
final class PaymentDiscrepancyWorkflowTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'discrepancy_key_secret', 'webhook_secret' => 'discrepancy_webhook_secret',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440,
        ]]);
    }

    public function test_the_hardening_migration_removes_duplicate_findings_keeping_the_lowest_id_and_can_run_again(): void
    {
        Schema::table('payment_discrepancies', function (Blueprint $table): void {
            $table->dropUnique('payment_discrepancies_subject_unique');
        });
        $row = fn (string $type, string $subject, int $minutes): int => DB::table('payment_discrepancies')->insertGetId([
            'type' => $type, 'subject_key' => $subject, 'coin_purchase_id' => null, 'wallet_account_id' => null,
            'detected_at' => now()->subMinutes($minutes), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $keep = $row('credit_without_purchase', 'p:1', 5);
        $dupeA = $row('credit_without_purchase', 'p:1', 4);
        $dupeB = $row('credit_without_purchase', 'p:1', 3);
        $otherType = $row('purchase_without_credit', 'p:1', 3);
        $otherSubject = $row('credit_without_purchase', 'p:2', 3);

        $migration = require database_path('migrations/2026_12_03_000001_harden_payment_discrepancies.php');
        $migration->removeDuplicates();
        $migration->removeDuplicates();

        $remaining = DB::table('payment_discrepancies')->orderBy('id')->pluck('id')->all();
        $this->assertSame([$keep, $otherType, $otherSubject], $remaining);
        $this->assertNotContains($dupeA, $remaining);
        $this->assertNotContains($dupeB, $remaining);

        Schema::table('payment_discrepancies', function (Blueprint $table): void {
            $table->unique(['type', 'subject_key'], 'payment_discrepancies_subject_unique');
        });
        $this->addToAssertionCount(1);
    }

    public function test_the_audit_upserts_findings_marks_gone_ones_cleared_by_audit_and_reopens_them_without_touching_money(): void
    {
        $member = $this->member();
        $purchase = $this->lostCredit($member);
        $ledgerBefore = WalletLedgerEntry::query()->count();

        $this->artisan('payments:audit-consistency')->assertFailed();
        $row = PaymentDiscrepancy::query()->sole();
        $this->assertSame('credited_without_ledger', $row->type);
        $this->assertSame($purchase->id, (int) $row->coin_purchase_id);
        $this->assertNull($row->wallet_account_id);
        $this->assertSame('open', $row->status);
        $this->assertSame(['user_id' => $member->id, 'status' => 'paid', 'total_coins' => 110, 'amount_minor' => 2000, 'coins_clawed_back' => 0, 'ledger_credit_units' => null], $row->details);
        $detectedAt = $row->detected_at;

        // A second run updates the same row (no duplicate) and leaves money alone.
        $this->travel(1)->hours();
        $this->artisan('payments:audit-consistency')->assertFailed();
        $row = PaymentDiscrepancy::query()->sole();
        $this->assertTrue($row->detected_at->equalTo($detectedAt));
        $this->assertTrue($row->last_seen_at->gt($detectedAt));
        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->balance($member));

        // Acknowledged findings keep their status while still found.
        $row->forceFill(['status' => 'acknowledged'])->save();
        $this->artisan('payments:audit-consistency')->assertFailed();
        $this->assertSame('acknowledged', $row->fresh()->status);

        // Fixed elsewhere (the ledger credit exists now): the audit clears it, never deletes it.
        $this->postLedgerCredit($member, $purchase);
        $this->artisan('payments:audit-consistency')->assertSuccessful();
        $cleared = PaymentDiscrepancy::query()->sole();
        $this->assertSame('resolved', $cleared->status);
        $this->assertSame('cleared_by_audit', $cleared->resolution);
        $this->assertNotNull($cleared->resolved_at);
        $this->assertNull($cleared->resolved_by_admin_id);

        // It comes back: the row reopens instead of piling up.
        DB::table('wallet_ledger_entries')->where('idempotency_key', 'coin-purchase:'.$purchase->id)->delete();
        WalletAccount::query()->where('user_id', $member->id)->update(['balance_units' => 0]);
        $this->artisan('payments:audit-consistency')->assertFailed();
        $reopened = PaymentDiscrepancy::query()->sole();
        $this->assertSame('open', $reopened->status);
        $this->assertNull($reopened->resolution);
        $this->assertNull($reopened->resolved_at);
    }

    public function test_the_monitor_page_lists_open_findings_with_what_can_be_repaired(): void
    {
        $member = $this->member();
        $this->lostCredit($member);
        $other = $this->member('Other', '+919000000001');
        $this->purchase($other);
        WalletAccount::query()->where('user_id', $other->id)->update(['balance_units' => 999]);
        $this->artisan('payments:audit-consistency');
        $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'discrepancies@finance.example.test');

        $this->get('/admin/payments/webhooks')->assertOk()->assertInertia(fn ($page) => $page
            ->has('discrepancies', 2)
            ->where('discrepancies', fn ($rows) => collect($rows)->pluck('repairable', 'type')->sortKeys()->all() === ['credited_without_ledger' => true, 'wallet_projection_mismatch' => false])
            ->where('can.review', true));
    }

    public function test_a_wallet_balance_mismatch_is_never_auto_repaired_and_can_be_acknowledged_and_resolved_with_a_note(): void
    {
        $member = $this->member();
        $this->purchase($member);
        WalletAccount::query()->where('user_id', $member->id)->update(['balance_units' => 500]);
        $this->artisan('payments:audit-consistency')->assertFailed();
        $row = PaymentDiscrepancy::query()->where('type', 'wallet_projection_mismatch')->sole();
        $this->assertNull($row->coin_purchase_id);
        $this->assertSame(['user_id' => $member->id, 'asset_type' => 'coins', 'balance_units' => 500, 'ledger_net_units' => 110], $row->details);
        $admin = $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'mismatch@finance.example.test');
        $base = "/admin/payments/monitoring/discrepancies/{$row->id}";

        $this->post("{$base}/repair", ['reason' => 'Try to fix the wallet balance automatically.'])
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'No in-app action repairs') && str_contains($message, 'moves the balance and the ledger together'));
        $this->assertSame(500, $this->balance($member));
        $this->assertSame(1, WalletLedgerEntry::query()->count());
        $this->assertSame('open', $row->fresh()->status);

        $this->post("{$base}/acknowledge")->assertSessionHas('success');
        $this->assertSame('acknowledged', $row->fresh()->status);
        $this->post("{$base}/resolve", ['note' => 'short'])->assertSessionHasErrors('note');
        $note = 'Balance corrected through the audited wallet adjustment #A-17.';
        $this->post("{$base}/resolve", ['note' => $note])->assertSessionHas('success');
        $resolved = $row->fresh();
        $this->assertSame('resolved', $resolved->status);
        $this->assertSame($note, $resolved->resolution);
        $this->assertSame($admin->id, (int) $resolved->resolved_by_admin_id);
        $this->assertSame(500, $this->balance($member), 'Resolving a note never edits a balance.');
        $this->assertSame(['payments.discrepancy_acknowledge', 'payments.discrepancy_resolve'], AdminAuditLog::query()->where('subject_type', PaymentDiscrepancy::class)->where('result', 'succeeded')->orderBy('id')->pluck('action')->all());

        // The same still-wrong balance does not reopen what a person resolved (nothing changed since the decision).
        $this->artisan('payments:audit-consistency')->assertFailed();
        $unchanged = $row->fresh();
        $this->assertSame('resolved', $unchanged->status);
        $this->assertSame($note, $unchanged->resolution);
        $this->assertSame($admin->id, (int) $unchanged->resolved_by_admin_id);
        $this->assertNull($unchanged->reopened_at);

        // The wallet keeps being used with the same gap (balance and ledger move together): still the same situation.
        $this->travel(1)->hours();
        $wallet = WalletAccount::query()->where('user_id', $member->id)->firstOrFail();
        $this->ledgerEntry($member, 'coins', 'credit', 40, 'admin_adjustment', 'x1');
        $wallet->forceFill(['balance_units' => 540])->save();
        $this->artisan('payments:audit-consistency')->assertFailed();
        $this->assertSame('resolved', $row->fresh()->status);

        // The gap changes: a human has to look again, and the earlier decision is kept in the history.
        $wallet->forceFill(['balance_units' => 900])->save();
        $this->artisan('payments:audit-consistency')->assertFailed();
        $reopened = $row->fresh();
        $this->assertSame('open', $reopened->status);
        $this->assertNull($reopened->resolution);
        $this->assertNotNull($reopened->reopened_at);
        $this->assertCount(1, $reopened->resolution_history);
        $this->assertSame($note, $reopened->resolution_history[0]['resolution']);
        $this->assertSame($admin->id, $reopened->resolution_history[0]['resolved_by_admin_id']);
        $this->assertSame(1, PaymentDiscrepancy::query()->count());

        // Resolved again and reopened again: the history only grows.
        $this->post("{$base}/resolve", ['note' => 'Second look: the balance was investigated again.'])->assertSessionHas('success');
        $wallet->forceFill(['balance_units' => 950])->save();
        $this->artisan('payments:audit-consistency')->assertFailed();
        $this->assertCount(2, $row->fresh()->resolution_history);
    }

    public function test_a_resolved_purchase_finding_stays_resolved_while_unchanged_and_reopens_only_when_its_details_change(): void
    {
        $member = $this->member();
        $purchase = $this->lostCredit($member);
        $this->artisan('payments:audit-consistency')->assertFailed();
        $row = PaymentDiscrepancy::query()->sole();
        $this->assertNotNull($row->details_hash);
        $this->assertSame('p:'.$purchase->id, $row->subject_key);
        $admin = $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'unchanged@finance.example.test');
        $note = 'Investigated: the member was compensated by hand.';
        $this->post("/admin/payments/monitoring/discrepancies/{$row->id}/resolve", ['note' => $note])->assertSessionHas('success');

        $this->travel(1)->hours();
        $this->artisan('payments:audit-consistency')->assertFailed();
        $still = $row->fresh();
        $this->assertSame('resolved', $still->status);
        $this->assertSame($note, $still->resolution);
        $this->assertTrue($still->last_seen_at->gt($row->last_seen_at));
        $this->assertNull($still->reopened_at);
        $this->assertNull($still->resolution_history);

        // The purchase facts change (a refund happened): reopened, previous decision kept.
        $purchase->forceFill(['status' => CoinPurchase::PARTIALLY_REFUNDED, 'refunded_minor' => 500])->save();
        $this->artisan('payments:audit-consistency')->assertFailed();
        $reopened = $row->fresh();
        $this->assertSame('open', $reopened->status);
        $this->assertSame($note, $reopened->resolution_history[0]['resolution']);
        $this->assertSame(1, PaymentDiscrepancy::query()->count());
    }

    public function test_repair_never_credits_a_refunded_or_disputed_purchase_whose_ledger_credit_is_missing(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['status' => CoinPurchase::REFUNDED, 'refunded_minor' => 2000, 'coins_clawed_back' => 60, 'clawback_shortfall' => 50]);
        DB::table('wallet_ledger_entries')->where('idempotency_key', 'coin-purchase:'.$purchase->id)->delete();
        WalletAccount::query()->where('user_id', $member->id)->update(['balance_units' => 0]);
        $this->artisan('payments:audit-consistency')->assertFailed();
        $row = PaymentDiscrepancy::query()->where('type', 'credited_without_ledger')->sole();
        $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'refunded@finance.example.test');

        $this->post("/admin/payments/monitoring/discrepancies/{$row->id}/repair", ['reason' => 'Try to restore the credit of a refunded purchase.'])->assertSessionHas('error');

        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertSame(0, $this->balance($member));
        $this->assertNull($purchase->fresh()->wallet_ledger_entry_id);
        $this->assertSame('open', $row->fresh()->status);
        $log = AdminAuditLog::query()->where('action', 'payments.discrepancy_repair')->sole();
        $this->assertSame('failed', $log->result);
        $this->assertSame('manual_review', $log->after_values['outcome']);

        // Every sign of refund or dispute history blocks it on its own, at the service as well.
        foreach ([
            ['status' => CoinPurchase::PARTIALLY_REFUNDED], ['refunded_minor' => 100], ['clawback_shortfall' => 5], ['coins_clawed_back' => 5],
            ['applied_refund_ids' => [7]], ['dispute_status' => 'open'], ['disputed_at' => now()],
        ] as $index => $history) {
            $plain = $this->lostCredit($this->member('History '.$index, '+9190000010'.$index));
            $plain->forceFill($history)->save();
            $this->assertSame('manual_review', app(PaymentRepairService::class)->repairPurchase($plain->fresh()), json_encode($history));
            $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$plain->id)->count());
        }

        // A plain paid purchase with the same gap is still repairable.
        $clean = $this->lostCredit($this->member('Clean', '+919000001999'));
        $this->assertSame('restored', app(PaymentRepairService::class)->repairPurchase($clean->fresh()));
    }

    public function test_an_unexpected_failure_during_repair_is_audited_as_failed_and_leaves_no_partial_state(): void
    {
        $member = $this->member();
        $purchase = $this->lostCredit($member);
        $this->artisan('payments:audit-consistency')->assertFailed();
        $row = PaymentDiscrepancy::query()->sole();
        $admin = $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'boom@finance.example.test');
        // The credit is posted first and the purchase is linked to it last: failing there must roll the credit back.
        CoinPurchase::saving(static function (): void {
            throw new RuntimeException('simulated failure');
        });

        $this->post("/admin/payments/monitoring/discrepancies/{$row->id}/repair", ['reason' => 'Repair that fails in the middle.'])
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'failed unexpectedly'));

        $this->assertSame(0, $this->balance($member));
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertSame('open', $row->fresh()->status);
        $log = AdminAuditLog::query()->where('action', 'payments.discrepancy_repair')->sole();
        $this->assertSame('failed', $log->result);
        $this->assertSame($admin->id, (int) $log->admin_user_id);
        $this->assertSame('exception', $log->after_values['outcome']);
        $this->assertSame(0, $log->after_values['ledger_credits']);
    }

    public function test_findings_are_unique_per_type_and_subject_and_two_audits_cannot_overlap(): void
    {
        $member = $this->member();
        $purchase = $this->lostCredit($member);
        $this->artisan('payments:audit-consistency')->assertFailed();
        $row = PaymentDiscrepancy::query()->sole();
        $this->assertSame('p:'.$purchase->id, $row->subject_key);

        // The database itself refuses a second row for the same finding (wallet findings have a NULL purchase id).
        $duplicate = fn (string $type, string $key) => PaymentDiscrepancy::query()->create([
            'type' => $type, 'subject_key' => $key, 'wallet_account_id' => $type === 'wallet_projection_mismatch' ? 77 : null,
            'detected_at' => now(), 'last_seen_at' => now(), 'status' => 'open',
        ]);
        $this->expectException(UniqueConstraintViolationException::class);
        try {
            $duplicate('wallet_projection_mismatch', 'w:77');
            $duplicate('wallet_projection_mismatch', 'w:77');
        } finally {
            $this->assertSame(1, PaymentDiscrepancy::query()->where('type', 'wallet_projection_mismatch')->count());
        }
    }

    public function test_a_manual_audit_is_skipped_while_another_one_holds_the_lock(): void
    {
        $member = $this->member();
        $this->lostCredit($member);
        $lock = Cache::lock('payments:audit-consistency', 60);
        $this->assertTrue($lock->get());

        $this->artisan('payments:audit-consistency')->expectsOutputToContain('already running')->assertSuccessful();
        $this->assertSame(0, PaymentDiscrepancy::query()->count());

        $lock->release();
        $this->artisan('payments:audit-consistency')->assertFailed();
        $this->assertSame(1, PaymentDiscrepancy::query()->count());
        // The command released its own lock: a third run is not blocked.
        $this->artisan('payments:audit-consistency')->assertFailed();
    }

    public function test_repair_restores_a_missing_ledger_credit_exactly_once_and_audits_before_and_after(): void
    {
        config(['admin.mfa.enforced' => true]);
        $member = $this->member();
        $purchase = $this->lostCredit($member);
        $this->artisan('payments:audit-consistency')->assertFailed();
        $row = PaymentDiscrepancy::query()->sole();
        $url = "/admin/payments/monitoring/discrepancies/{$row->id}/repair";
        $reason = 'Confirmed with finance: credit never reached the wallet.';

        $viewer = $this->enrolledAdmin('viewer@example.test', ['payments.view']);
        $this->verifiedSession($viewer, 30);
        $this->post($url, ['reason' => $reason])->assertForbidden();

        $finance = $this->enrolledAdmin('finance@example.test', ['payments.view', 'payments.reconcile']);
        $this->verifiedSession($finance, 11 * 60);
        $this->post($url, ['reason' => $reason])->assertRedirectContains('/admin/mfa/confirm');
        $this->assertSame(0, $this->balance($member));

        $this->verifiedSession($finance, 30);
        $this->post($url, ['reason' => 'short'])->assertSessionHasErrors('reason');
        $this->assertSame(0, $this->balance($member));
        $this->post($url, ['reason' => $reason])->assertSessionHas('success');

        $this->assertSame(110, $this->balance($member));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $entry = WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->sole();
        $this->assertSame('credit', $entry->direction);
        $this->assertSame(110, (int) $entry->units);
        $this->assertSame($entry->id, (int) $purchase->fresh()->wallet_ledger_entry_id);
        $resolved = $row->fresh();
        $this->assertSame('resolved', $resolved->status);
        $this->assertStringStartsWith('repaired (restored): '.$reason, (string) $resolved->resolution);
        $this->assertSame($finance->id, (int) $resolved->resolved_by_admin_id);
        $log = AdminAuditLog::query()->where('action', 'payments.discrepancy_repair')->sole();
        $this->assertSame('succeeded', $log->result);
        $this->assertSame($finance->id, (int) $log->admin_user_id);
        $this->assertSame($reason, $log->reason);
        $this->assertSame(0, $log->before_values['ledger_credits']);
        $this->assertSame(0, $log->before_values['wallet_balance']);
        $this->assertSame(1, $log->after_values['ledger_credits']);
        $this->assertSame(110, $log->after_values['wallet_balance']);
        $this->assertSame('restored', $log->after_values['outcome']);

        // Run twice: the page action refuses a resolved finding, and the service itself is idempotent.
        $this->verifiedSession($finance, 30);
        $this->post($url, ['reason' => $reason])->assertSessionHas('error');
        $this->assertSame('already_consistent', app(PaymentRepairService::class)->repairPurchase($purchase->fresh()));
        $this->assertSame(110, $this->balance($member));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->artisan('payments:audit-consistency')->assertSuccessful();
        $this->assertSame('resolved', $row->fresh()->status, 'A repaired finding stays resolved.');
        $this->assertStringStartsWith('repaired', (string) $row->fresh()->resolution);
    }

    public function test_repair_refuses_a_member_whose_wallet_balance_already_differs_from_the_ledger(): void
    {
        $member = $this->member();
        $purchase = $this->lostCredit($member);
        WalletAccount::query()->where('user_id', $member->id)->update(['balance_units' => 300]);
        $this->artisan('payments:audit-consistency')->assertFailed();
        $row = PaymentDiscrepancy::query()->where('type', 'credited_without_ledger')->sole();
        $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'refuse@finance.example.test');

        $this->post("/admin/payments/monitoring/discrepancies/{$row->id}/repair", ['reason' => 'Try to restore the credit anyway.'])
            ->assertSessionHas('error');

        $this->assertSame(300, $this->balance($member));
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertSame('open', $row->fresh()->status);
        $log = AdminAuditLog::query()->where('action', 'payments.discrepancy_repair')->sole();
        $this->assertSame('failed', $log->result);
        $this->assertSame('manual_review', $log->after_values['outcome']);
    }

    public function test_repair_credits_a_captured_but_uncredited_purchase_exactly_once_through_the_normal_settlement(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null, 'provider_order_id' => 'order_UNC', 'mode' => 'test']);
        Http::fake(['api.razorpay.com/v1/orders/order_UNC/payments' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [
            ['id' => 'pay_UNC1', 'order_id' => 'order_UNC', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured'],
        ]])]);
        $row = PaymentDiscrepancy::query()->create([
            'type' => 'ledger_without_credited_purchase', 'coin_purchase_id' => $purchase->id, 'details' => ['status' => 'created'],
            'detected_at' => now(), 'last_seen_at' => now(), 'status' => 'open',
        ]);
        $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'uncredited@finance.example.test');
        $url = "/admin/payments/monitoring/discrepancies/{$row->id}/repair";

        $this->post($url, ['reason' => 'Razorpay shows the payment captured; webhook never arrived.'])->assertSessionHas('success');

        $fresh = $purchase->fresh();
        $this->assertSame(CoinPurchase::PAID, $fresh->status);
        $this->assertSame('pay_UNC1', $fresh->provider_payment_id);
        $this->assertSame(110, $this->balance($member));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertSame('resolved', $row->fresh()->status);

        // Run again (page and service): still one credit.
        $this->post($url, ['reason' => 'Second attempt at the same repair.'])->assertSessionHas('error');
        $this->assertSame('already_consistent', app(PaymentRepairService::class)->repairPurchase($purchase->fresh()));
        $this->assertSame(110, $this->balance($member));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
    }

    public function test_repair_of_a_purchase_whose_ledger_credit_exists_but_status_never_updated_does_not_credit_twice(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['status' => CoinPurchase::PROCESSING, 'provider_payment_id' => null, 'paid_at' => null, 'provider_order_id' => 'order_HALF', 'mode' => 'test']);
        // The helper credited the ledger and wallet for credited statuses only; do it as the half-finished state.
        $this->postLedgerCredit($member, $purchase);
        Http::fake(['api.razorpay.com/v1/orders/order_HALF/payments' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [
            ['id' => 'pay_HALF1', 'order_id' => 'order_HALF', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured'],
        ]])]);
        $this->artisan('payments:audit-consistency')->assertFailed();
        $row = PaymentDiscrepancy::query()->where('type', 'ledger_without_credited_purchase')->sole();
        $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'half@finance.example.test');

        $this->post("/admin/payments/monitoring/discrepancies/{$row->id}/repair", ['reason' => 'Ledger already has the credit; finish the purchase.'])->assertSessionHas('success');

        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
        $this->assertSame(110, $this->balance($member));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
    }

    public function test_a_gateway_outage_during_repair_credits_nothing_and_leaves_the_finding_open(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null, 'provider_order_id' => 'order_DOWN', 'mode' => 'test']);
        Http::fake(['api.razorpay.com/*' => Http::response(['error' => ['code' => 'SERVER_ERROR', 'description' => 'down']], 500)]);
        $row = PaymentDiscrepancy::query()->create([
            'type' => 'ledger_without_credited_purchase', 'coin_purchase_id' => $purchase->id, 'detected_at' => now(), 'last_seen_at' => now(), 'status' => 'open',
        ]);
        $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'down@finance.example.test');

        $this->post("/admin/payments/monitoring/discrepancies/{$row->id}/repair", ['reason' => 'Razorpay was down when this was tried.'])->assertSessionHas('error');

        $this->assertSame(CoinPurchase::CREATED, $purchase->fresh()->status);
        $this->assertSame(0, $this->balance($member));
        $this->assertSame('open', $row->fresh()->status);
        $this->assertSame('gateway_error', AdminAuditLog::query()->where('action', 'payments.discrepancy_repair')->sole()->after_values['outcome']);
    }

    public function test_resolving_needs_the_permission(): void
    {
        $row = PaymentDiscrepancy::query()->create(['type' => 'duplicate_payments', 'coin_purchase_id' => 1, 'detected_at' => now(), 'last_seen_at' => now(), 'status' => 'open']);
        $this->loginWithPermissions(['payments.view'], 'readonly@finance.example.test');

        foreach (['acknowledge', 'resolve', 'repair'] as $action) {
            $this->post("/admin/payments/monitoring/discrepancies/{$row->id}/{$action}", ['note' => 'A long enough note here.', 'reason' => 'A long enough reason here.'])->assertForbidden();
        }
        $this->assertSame('open', $row->fresh()->status);
    }

    // ------------------------------------------------------------------ helpers

    /** A credited purchase whose ledger credit and wallet credit never happened (the repairable state). */
    private function lostCredit(User $member): CoinPurchase
    {
        $purchase = $this->purchase($member);
        DB::table('wallet_ledger_entries')->where('idempotency_key', 'coin-purchase:'.$purchase->id)->delete();
        WalletAccount::query()->where('user_id', $member->id)->update(['balance_units' => 0]);

        return $purchase;
    }

    private function postLedgerCredit(User $member, CoinPurchase $purchase): void
    {
        $wallet = WalletAccount::query()->firstOrCreate(['user_id' => $member->id, 'asset_type' => 'coins'], ['unit_code' => 'COIN', 'is_active' => true]);
        $wallet->forceFill(['balance_units' => (int) $wallet->balance_units + 110])->save();
        WalletLedgerEntry::query()->forceCreate([
            'wallet_account_id' => $wallet->id, 'direction' => 'credit', 'units' => 110, 'balance_after' => $wallet->balance_units,
            'idempotency_key' => 'coin-purchase:'.$purchase->id, 'reference_type' => 'coin_purchase', 'reference_id' => (string) $purchase->id,
            'reason' => 'Coin purchase', 'created_at' => now(),
        ]);
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    /** @param list<string> $permissions */
    private function enrolledAdmin(string $email, array $permissions): AdminUser
    {
        $role = AdminRole::query()->create(['name' => 'Role '.$email, 'slug' => 'role-'.md5($email)]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', [...$permissions, 'dashboard.view'])->pluck('id'));
        $admin = AdminUser::query()->create(['name' => 'Test Administrator', 'email' => $email, 'password' => Hash::make('correct-horse-battery-1'), 'is_active' => true]);
        $admin->roles()->attach($role->id);
        $admin->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32)])->save();
        app(AdminMfaService::class)->confirmEnrolment($admin);

        return $admin->fresh();
    }

    private function verifiedSession(AdminUser $admin, int $secondsAgo): void
    {
        $this->actingAsAdmin($admin->fresh())->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => time() - $secondsAgo,
            AdminMfaService::SESSION_EPOCH => AdminMfaService::epochOf($admin->fresh()),
        ]);
    }
}
