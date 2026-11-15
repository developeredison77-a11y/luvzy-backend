<?php

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\WalletReconciliationService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminWalletLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_adjustments_are_transactional_idempotent_and_immutable(): void
    {
        $admin = $this->loginAs('finance-manager');
        $user = User::factory()->create();
        $wallet = WalletAccount::query()->create(['user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN']);
        $key = (string) Str::uuid();

        $this->patch('/admin/wallets/'.$wallet->id.'/adjustments', [
            'direction' => 'credit', 'units' => 120, 'idempotency_key' => $key,
            'reason' => 'Approved coin wallet correction after reconciliation.',
        ])->assertRedirect();

        $this->assertSame(120, $wallet->fresh()->balance_units);
        $entry = WalletLedgerEntry::query()->where('idempotency_key', $key)->firstOrFail();
        $entry->update(['units' => 999]);
        $this->assertSame(120, $entry->fresh()->units);

        $this->patch('/admin/wallets/'.$wallet->id.'/adjustments', [
            'direction' => 'credit', 'units' => 120, 'idempotency_key' => $key,
            'reason' => 'Same idempotent request is replayed.',
        ])->assertRedirect();

        $this->assertSame(120, $wallet->fresh()->balance_units);
        $this->assertSame(1, WalletLedgerEntry::query()->count());
        $this->assertDatabaseCount('admin_audit_logs', 2);
        $this->assertSame([], app(WalletReconciliationService::class)->mismatches());

        $this->patch('/admin/wallets/'.$wallet->id.'/adjustments', [
            'direction' => 'debit', 'units' => 121, 'idempotency_key' => (string) Str::uuid(),
            'reason' => 'Attempt to debit more than the recorded balance.',
        ])->assertSessionHasErrors('units');
        $this->assertSame(120, $wallet->fresh()->balance_units);

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'wallets.adjustment',
            'subject_id' => (string) $wallet->id,
        ]);
    }

    public function test_reconciliation_detects_projection_mismatch_without_repairing_it(): void
    {
        $user = User::factory()->create();
        $wallet = WalletAccount::query()->create(['user_id' => $user->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE']);
        $wallet->forceFill(['balance_units' => 42])->save();

        $mismatches = app(WalletReconciliationService::class)->mismatches();
        $this->assertCount(1, $mismatches);
        $this->assertSame(42, $mismatches[0]['projected']);
        $this->assertSame(0, $mismatches[0]['ledger']);
        $this->assertSame(42, $wallet->fresh()->balance_units);
    }

    public function test_user_deletion_preserves_wallet_and_ledger_history(): void
    {
        $user = User::factory()->create();
        $wallet = WalletAccount::query()->create(['user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN']);
        WalletLedgerEntry::query()->create([
            'wallet_account_id' => $wallet->id,
            'direction' => 'credit',
            'units' => 25,
            'balance_after' => 25,
            'idempotency_key' => (string) Str::uuid(),
            'reason' => 'Preserve historical wallet activity after account removal.',
        ]);

        $user->delete();

        $this->assertDatabaseHas('wallet_accounts', ['id' => $wallet->id, 'user_id' => null]);
        $this->assertDatabaseHas('wallet_ledger_entries', ['wallet_account_id' => $wallet->id, 'units' => 25]);
    }

    public function test_wallet_pages_require_finance_permission(): void
    {
        $user = User::factory()->create();
        $wallet = WalletAccount::query()->create(['user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN']);
        $this->loginAs('customer-support');

        $this->get('/admin/wallets')->assertForbidden();
        $this->patch('/admin/wallets/'.$wallet->id.'/adjustments', [
            'direction' => 'credit', 'units' => 1, 'idempotency_key' => (string) Str::uuid(), 'reason' => 'Not an authorized finance change.',
        ])->assertForbidden();
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Finance Operator',
            'email' => $roleSlug.'@wallet.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
