<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Shared setup for admin payments, calls and finance-analytics tests. Requires AdminAccessSeeder to have run. */
trait AdminFinanceFixtures
{
    use WithdrawalProofFixtures;

    protected function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Finance Operator '.$roleSlug,
            'email' => $roleSlug.'@finance.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple'])->assertRedirect();

        return $admin;
    }

    /** @param list<string> $permissions */
    protected function loginWithPermissions(array $permissions, string $email = 'custom@finance.example.test'): AdminUser
    {
        $role = AdminRole::query()->create(['name' => 'Custom '.$email, 'slug' => 'custom-'.Str::slug($email)]);
        // Sign-in itself requires dashboard.view, so every custom role gets it.
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', [...$permissions, 'dashboard.view'])->pluck('id'));
        $admin = AdminUser::query()->create(['name' => 'Custom Admin', 'email' => $email, 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach($role->id);
        $this->post('/admin/login', ['email' => $email, 'password' => 'correct-horse-battery-staple'])->assertRedirect();

        return $admin;
    }

    protected function member(string $name = 'Asha Member', ?string $phone = '+919876543210'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['phone_number' => $phone, 'status' => 'active'])->save();

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    protected function purchase(User $user, array $attributes = []): CoinPurchase
    {
        static $sequence = 0;
        $sequence++;
        $attributes += [
            'user_id' => $user->id, 'package_name' => 'Starter', 'package_code' => 'STARTER', 'coin_amount' => 100, 'bonus_coins' => 10,
            'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR', 'idempotency_key' => 'purchase-key-'.$sequence,
            'provider' => 'razorpay', 'status' => CoinPurchase::PAID, 'provider_order_id' => 'order_T'.$sequence,
            'provider_payment_id' => 'pay_T'.$sequence, 'paid_at' => now(),
        ];

        $purchase = CoinPurchase::query()->forceCreate($attributes);
        // A paid purchase has credited the wallet; mirror that so clawback tests operate on a real balance.
        if (in_array($purchase->status, CoinPurchase::CREDITED_STATUSES, true)) {
            $wallet = WalletAccount::query()->firstOrCreate(['user_id' => $user->id, 'asset_type' => 'coins'], ['unit_code' => 'COIN', 'is_active' => true]);
            $wallet->forceFill(['balance_units' => (int) $wallet->balance_units + $purchase->total_coins])->save();
            WalletLedgerEntry::query()->forceCreate([
                'wallet_account_id' => $wallet->id, 'direction' => 'credit', 'units' => $purchase->total_coins, 'balance_after' => $wallet->balance_units,
                'idempotency_key' => 'coin-purchase:'.$purchase->id, 'reference_type' => 'coin_purchase', 'reference_id' => (string) $purchase->id,
                'reason' => 'Coin purchase · '.$purchase->package_name, 'created_at' => $purchase->paid_at ?? now(),
            ]);
        }

        return $purchase;
    }

    /** @param array<string, mixed> $attributes */
    protected function callSession(User $caller, User $callee, array $attributes = []): CallSession
    {
        static $sequence = 0;
        $sequence++;
        $createdAt = $attributes['created_at'] ?? now();
        unset($attributes['created_at']);
        $attributes += [
            'caller_id' => $caller->id, 'callee_id' => $callee->id, 'type' => 'video', 'mode' => 'direct', 'status' => CallSession::STATUS_ENDED,
            'channel_name' => 'lvz_test_'.$sequence, 'idempotency_key' => 'call-key-'.$sequence, 'rate_coins_per_minute' => 40, 'is_billable' => true,
            'commission_percentage' => '30.00', 'coin_value_micro_inr' => 200000, 'billed_minutes' => 3, 'coins_charged' => 120, 'host_earnings_paise' => 720,
            'answered_at' => Carbon::parse($createdAt)->addSeconds(10), 'ended_at' => Carbon::parse($createdAt)->addSeconds(200), 'end_reason' => 'hangup',
            'ended_by_user_id' => $caller->id,
        ];

        $call = CallSession::query()->create($attributes);
        $call->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();

        return $call->fresh();
    }

    protected function ledgerEntry(User $user, string $asset, string $direction, int $units, string $referenceType, string $referenceId, ?Carbon $at = null): WalletLedgerEntry
    {
        static $sequence = 0;
        $sequence++;
        $wallet = WalletAccount::query()->firstOrCreate(['user_id' => $user->id, 'asset_type' => $asset], ['unit_code' => $asset === 'coins' ? 'COIN' : 'INR_PAISE', 'is_active' => true]);

        return WalletLedgerEntry::query()->forceCreate([
            'wallet_account_id' => $wallet->id, 'direction' => $direction, 'units' => $units, 'balance_after' => 0,
            'idempotency_key' => 'fixture-ledger-'.$sequence, 'reference_type' => $referenceType, 'reference_id' => $referenceId,
            'reason' => 'Fixture entry', 'created_at' => $at ?? now(),
        ]);
    }
}
