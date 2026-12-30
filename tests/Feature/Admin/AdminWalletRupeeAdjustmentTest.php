<?php

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminWalletRupeeAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->loginAsFinanceManager();
    }

    public function test_rupee_amounts_are_recorded_as_exact_paise(): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');

        foreach ([['1', 100], ['100', 10000], ['100.50', 10050], ['1250.75', 125075]] as [$amount, $paise]) {
            $before = $wallet->fresh()->balance_units;
            $this->adjust($wallet, ['amount_inr' => $amount])->assertSessionHasNoErrors()->assertRedirect();

            $this->assertSame($before + $paise, $wallet->fresh()->balance_units);
            $this->assertSame($paise, WalletLedgerEntry::query()->orderByDesc('id')->firstOrFail()->units);
        }

        $this->assertSame(145225, $wallet->fresh()->balance_units);
    }

    public function test_a_single_decimal_digit_means_tens_of_paise(): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');

        $this->adjust($wallet, ['amount_inr' => '100.5'])->assertSessionHasNoErrors();

        $this->assertSame(10050, $wallet->fresh()->balance_units);
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_rupee_amounts_are_rejected(mixed $amount): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');

        $this->adjust($wallet, ['amount_inr' => $amount])->assertSessionHasErrors('amount_inr');

        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $wallet->fresh()->balance_units);
    }

    public static function invalidAmounts(): array
    {
        return [
            'three decimals' => ['1.234'],
            'negative' => ['-1'],
            'exponent' => ['1e3'],
            'comma' => ['1,000'],
            'zero' => ['0'],
            'zero with decimals' => ['0.00'],
            'empty' => [''],
            'letters' => ['abc'],
            'inner space' => ['1 000'],
            'number instead of string' => [100.5],
            'array' => [['100']],
            'over the eleven digit limit' => ['10000000000'],
            'leading zeros' => ['007'],
            'missing whole part' => ['.5'],
            'trailing dot' => ['5.'],
            'plus sign' => ['+1'],
            'rupee sign' => ['₹1'],
        ];
    }

    public function test_surrounding_whitespace_is_trimmed_like_every_other_input(): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');

        $this->adjust($wallet, ['amount_inr' => ' 1'])->assertSessionHasNoErrors();

        $this->assertSame(100, $wallet->fresh()->balance_units);
    }

    public function test_rupee_amounts_are_rejected_for_coin_wallets(): void
    {
        $wallet = $this->wallet('coins', 'COIN');

        $this->adjust($wallet, ['amount_inr' => '5'])
            ->assertSessionHasErrors(['amount_inr' => 'Rupee amounts apply only to INR wallets.']);

        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_units_and_amount_together_are_rejected(): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');

        $this->adjust($wallet, ['units' => 5, 'amount_inr' => '5'])->assertSessionHasErrors(['units', 'amount_inr']);

        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_integer_units_still_work_on_inr_wallets(): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');

        $this->adjust($wallet, ['units' => 250])->assertSessionHasNoErrors();

        $this->assertSame(250, $wallet->fresh()->balance_units);
    }

    public function test_rupee_debit_larger_than_balance_is_rejected(): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');
        $this->adjust($wallet, ['amount_inr' => '10']);

        $this->adjust($wallet, ['direction' => 'debit', 'amount_inr' => '10.01'])->assertSessionHasErrors('units');

        $this->assertSame(1000, $wallet->fresh()->balance_units);
        $this->assertSame(1, WalletLedgerEntry::query()->count());
    }

    public function test_show_page_props_stay_in_integer_paise(): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');
        $this->adjust($wallet, ['amount_inr' => '100.50']);

        $this->get('/admin/wallets/'.$wallet->id)->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Wallets/Show')
            ->where('wallet.balance', 10050)
            ->where('wallet.unitCode', 'INR_PAISE')
            ->where('entries.data.0.units', 10050)
            ->where('entries.data.0.balanceAfter', 10050));
    }

    public function test_smallest_and_largest_amounts_are_exact(): void
    {
        $smallest = $this->wallet('earnings', 'INR_PAISE');
        $largest = $this->wallet('earnings', 'INR_PAISE');

        $this->adjust($smallest, ['amount_inr' => '0.01'])->assertSessionHasNoErrors();
        $this->adjust($largest, ['amount_inr' => '9999999999.99'])->assertSessionHasNoErrors();

        $this->assertSame(1, $smallest->fresh()->balance_units);
        $this->assertSame(999999999999, $largest->fresh()->balance_units);
    }

    public function test_replaying_a_rupee_adjustment_does_not_credit_twice(): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');
        $key = (string) Str::uuid();

        $this->adjust($wallet, ['amount_inr' => '100.50', 'idempotency_key' => $key])->assertSessionHasNoErrors();
        $this->adjust($wallet, ['amount_inr' => '100.50', 'idempotency_key' => $key])->assertSessionHasNoErrors();
        // The same operation written as paise is still the same operation.
        $this->adjust($wallet, ['units' => 10050, 'idempotency_key' => $key])->assertSessionHasNoErrors();

        $this->assertSame(10050, $wallet->fresh()->balance_units);
        $this->assertSame(1, WalletLedgerEntry::query()->count());

        $this->adjust($wallet, ['amount_inr' => '100.51', 'idempotency_key' => $key])->assertSessionHasErrors('idempotency_key');

        $this->assertSame(10050, $wallet->fresh()->balance_units);
        $this->assertSame(1, WalletLedgerEntry::query()->count());
    }

    public function test_a_rupee_debit_leaves_earlier_history_unchanged(): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');
        $this->adjust($wallet, ['amount_inr' => '1250.75']);
        $before = WalletLedgerEntry::query()->firstOrFail()->getAttributes();

        $this->adjust($wallet, ['direction' => 'debit', 'amount_inr' => '100.50'])->assertSessionHasNoErrors();

        $this->assertSame(115025, $wallet->fresh()->balance_units);
        $this->assertSame($before, WalletLedgerEntry::query()->orderBy('id')->firstOrFail()->getAttributes());
        $debit = WalletLedgerEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(['debit', 10050, 115025], [$debit->direction, $debit->units, $debit->balance_after]);
    }

    public function test_an_adjustment_without_any_amount_is_rejected(): void
    {
        $wallet = $this->wallet('earnings', 'INR_PAISE');

        $this->adjust($wallet, [])->assertSessionHasErrors(['units', 'amount_inr']);

        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_boolean_units_are_rejected(): void
    {
        foreach ([['coins', 'COIN'], ['earnings', 'INR_PAISE']] as [$asset, $unit]) {
            $wallet = $this->wallet($asset, $unit);

            foreach ([true, false] as $flag) {
                $this->patchJson('/admin/wallets/'.$wallet->id.'/adjustments', [
                    'direction' => 'credit',
                    'units' => $flag,
                    'idempotency_key' => (string) Str::uuid(),
                    'reason' => 'Approved wallet correction after reconciliation.',
                ])->assertUnprocessable()->assertJsonValidationErrors('units');
            }

            $this->assertSame(0, $wallet->fresh()->balance_units);
        }

        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    private function wallet(string $asset, string $unit): WalletAccount
    {
        return WalletAccount::query()->create(['user_id' => User::factory()->create()->id, 'asset_type' => $asset, 'unit_code' => $unit]);
    }

    private function adjust(WalletAccount $wallet, array $payload): TestResponse
    {
        return $this->patch('/admin/wallets/'.$wallet->id.'/adjustments', $payload + [
            'direction' => 'credit',
            'idempotency_key' => (string) Str::uuid(),
            'reason' => 'Approved wallet correction after reconciliation.',
        ]);
    }

    private function loginAsFinanceManager(): void
    {
        $admin = AdminUser::query()->create([
            'name' => 'Finance Operator',
            'email' => 'finance-manager@wallet.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);
    }
}
