<?php

declare(strict_types=1);

namespace Tests\Feature\Fraud;

use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Services\Fraud\PayoutAccountFingerprintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** F3: a keyed hash of account number + IFSC finds a bank account shared by several hosts. */
final class PayoutAccountFingerprintTest extends TestCase
{
    use RefreshDatabase;

    private function host(): User
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true])->save();
        $host->profile()->create(['account_type' => 'girl']);

        return $host->fresh();
    }

    private function save(User $host, string $number = '123456789012', string $ifsc = 'ABCD0123456'): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($host)->postJson('/api/v1/host/payout-account', [
            'account_holder_name' => 'Holder', 'bank_name' => 'Example Bank', 'account_number' => $number, 'ifsc_code' => $ifsc,
        ])->assertCreated();
    }

    private function sharing(): PayoutAccountFingerprintService
    {
        return app(PayoutAccountFingerprintService::class);
    }

    public function test_two_hosts_saving_the_same_account_see_each_other_and_a_different_account_does_not(): void
    {
        [$one, $two, $other] = [$this->host(), $this->host(), $this->host()];
        $this->save($one);
        $this->save($two, '123456789012', 'abcd0123456');
        $this->save($other, '999999999999');

        $this->assertSame([$two->id], $this->sharing()->sharedHostIds($one->id));
        $this->assertSame([$one->id], $this->sharing()->sharedHostIds($two->id));
        $this->assertSame([], $this->sharing()->sharedHostIds($other->id));
        $this->assertSame([], $this->sharing()->sharedHostIds($this->host()->id));
    }

    public function test_the_fingerprint_is_a_keyed_hash_and_follows_a_changed_account(): void
    {
        $host = $this->host();
        $this->save($host);

        $stored = HostPayoutAccount::query()->where('user_id', $host->id)->firstOrFail();
        $this->assertSame(hash_hmac('sha256', 'payout_account|123456789012|ABCD0123456', (string) config('referrals.signal_key')), $stored->account_fingerprint);
        $this->assertStringNotContainsString('123456789012', (string) $stored->account_fingerprint);

        $this->save($host, '555555555555');
        $this->assertNotSame($stored->account_fingerprint, $stored->fresh()->account_fingerprint);
        $this->assertSame(PayoutAccountFingerprintService::fingerprint('555555555555', 'ABCD0123456'), $stored->fresh()->account_fingerprint);
    }

    public function test_the_fingerprint_is_not_unique_so_sharing_never_blocks_a_save(): void
    {
        [$one, $two] = [$this->host(), $this->host()];
        $this->save($one);
        $this->save($two);

        $this->assertSame(2, HostPayoutAccount::query()->whereNotNull('account_fingerprint')->distinct()->count('user_id'));
        $this->assertSame(1, HostPayoutAccount::query()->distinct()->count('account_fingerprint'));
    }

    public function test_the_backfill_fills_only_the_new_column_and_is_idempotent(): void
    {
        [$one, $two] = [$this->host(), $this->host()];
        foreach ([$one, $two] as $host) {
            HostPayoutAccount::query()->forceCreate([
                'user_id' => $host->id, 'account_holder_name' => 'Holder', 'bank_name' => 'Example Bank', 'account_number' => '123456789012',
                'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456', 'verification_status' => 'verified', 'verified_at' => now(),
            ]);
        }
        $before = DB::table('host_payout_accounts')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->assertNull($before[0]['account_fingerprint']);

        $this->artisan('payouts:fingerprint-backfill', ['--chunk' => 1])->expectsOutputToContain('2 account(s) fingerprinted, 0 skipped.')->assertSuccessful();
        $once = DB::table('host_payout_accounts')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->artisan('payouts:fingerprint-backfill')->expectsOutputToContain('0 account(s) fingerprinted')->assertSuccessful();
        $twice = DB::table('host_payout_accounts')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        $this->assertSame($once, $twice);
        foreach ($once as $index => $row) {
            $this->assertNotNull($row['account_fingerprint']);
            $this->assertNotNull($row['bank_fingerprint']);
            $unchanged = array_diff_key($row, ['account_fingerprint' => 1, 'bank_fingerprint' => 1]);
            $this->assertSame(array_diff_key($before[$index], ['account_fingerprint' => 1, 'bank_fingerprint' => 1]), $unchanged);
        }
        $this->assertSame([$two->id], $this->sharing()->sharedHostIds($one->id));
        $this->assertSame('verified', HostPayoutAccount::query()->where('user_id', $one->id)->value('verification_status'));
    }
}
