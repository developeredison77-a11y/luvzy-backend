<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Services\Admin\AdminMfaService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

final class AdminPayoutAccountSubmissionsTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    private const NUMBER = '998877665544';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_only_an_approver_reaches_the_submissions(): void
    {
        $account = $this->account();
        $urls = ['/admin/payout-accounts', '/admin/payout-accounts/'.$account->id];

        foreach ($urls as $url) {
            $this->get($url)->assertRedirect('/admin/login');
        }

        // A host signed in to the app is not an administrator.
        $token = $account->user->createToken('app')->plainTextToken;
        foreach ($urls as $url) {
            $this->withToken($token)->get($url)->assertRedirect('/admin/login');
        }

        // Either permission alone is not enough.
        foreach (['withdrawals.review', 'withdrawals.approve'] as $only) {
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            $admin = $this->loginWithPermissions([$only, 'users.view'], str_replace('.', '-', $only).'@finance.example.test');
            $this->assertAuthenticatedAs($admin, 'admin');
            foreach ($urls as $url) {
                $this->get($url)->assertForbidden();
            }
        }
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'like', 'payout_accounts.%')->count());
    }

    public function test_a_stale_mfa_check_is_asked_again(): void
    {
        config(['admin.mfa.enforced' => true]);
        $account = $this->account();
        $admin = AdminUser::query()->create(['name' => 'Stale', 'email' => 'stale@example.test', 'password' => Hash::make('correct-horse-battery-1'), 'is_active' => true]);
        $admin->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()->subDay()])->save();
        $role = AdminRole::query()->create(['slug' => 'stale-approver', 'name' => 'Custom']);
        $role->permissions()->attach(AdminPermission::query()->whereIn('slug', ['withdrawals.review', 'withdrawals.approve'])->pluck('id'));
        $admin->roles()->attach($role->id);
        $admin = $admin->fresh();
        $this->actingAsAdmin($admin)->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => time() - 3600,
            AdminMfaService::SESSION_EPOCH => AdminMfaService::epochOf($admin),
            AdminMfaService::SESSION_LOGIN_EPOCH => AdminMfaService::epochOf($admin),
        ]);

        foreach (['/admin/payout-accounts', '/admin/payout-accounts/'.$account->id] as $url) {
            $response = $this->get($url)->assertRedirect();
            $this->assertStringContainsString('/admin/mfa/confirm', (string) $response->headers->get('Location'));
        }
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'like', 'payout_accounts.%')->count());
    }

    public function test_the_list_shows_full_details_filtered_and_audited_without_bank_values(): void
    {
        $pending = $this->account();
        $verified = $this->account('verified', '111122223333');
        $this->loginAs('finance-manager');

        $response = $this->get('/admin/payout-accounts')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/PayoutAccounts/Index')
            ->where('filters.status', 'pending')
            ->where('counts', ['all' => 2, 'pending' => 1, 'verified' => 1])
            ->has('accounts.data', 1)
            ->where('accounts.data.0.id', $pending->id)
            ->where('accounts.data.0.hostId', $pending->user_id)
            ->where('accounts.data.0.hostName', 'Asha Member')
            ->where('accounts.data.0.accountHolderName', 'Asha Holder')
            ->where('accounts.data.0.bankName', 'Secret Bank')
            ->where('accounts.data.0.accountNumber', self::NUMBER)
            ->where('accounts.data.0.ifscCode', 'ABCD0123456'));
        $this->assertNoStore((string) $response->headers->get('Cache-Control'));

        $this->get('/admin/payout-accounts?status=verified')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('accounts.data', 1)->where('accounts.data.0.id', $verified->id)->where('accounts.data.0.accountNumber', '111122223333'));
        $this->get('/admin/payout-accounts?status=all')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('accounts.data', 2)->where('accounts.data.0.id', $pending->id)->where('accounts.data.1.id', $verified->id));
        $this->get('/admin/payout-accounts?status=rejected')->assertRedirect()->assertSessionHasErrors('status');

        $logs = AdminAuditLog::query()->where('action', 'payout_accounts.list_viewed')->orderBy('id')->get();
        $this->assertCount(3, $logs);
        $this->assertEquals(['status_filter' => 'pending', 'page' => 1, 'account_ids' => [$pending->id]], $logs[0]->after_values);
        $this->assertNoBankValues((string) json_encode($logs->toArray()));
    }

    public function test_the_list_paginates_and_keeps_the_filter(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->account();
        }
        $this->loginAs('finance-manager');

        $this->get('/admin/payout-accounts?status=all')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('accounts.data', 20)
            ->where('accounts.last_page', 2)
            ->where('accounts.next_page_url', fn (string $url): bool => str_contains($url, 'status=all') && str_contains($url, 'page=2')));
        $this->get('/admin/payout-accounts?status=all&page=2')->assertInertia(fn (AssertableInertia $page) => $page->has('accounts.data', 5));
    }

    public function test_the_detail_shows_host_and_history_and_hides_the_phone_without_the_contact_permission(): void
    {
        $account = $this->account();
        DB::table('host_payout_account_audits')->insert([
            'host_payout_account_id' => $account->id, 'user_id' => $account->user_id, 'action' => 'created',
            'changed_fields' => json_encode(['bank_name', 'account_number']), 'created_at' => now()->subHour(),
        ]);
        $this->loginWithPermissions(['withdrawals.review', 'withdrawals.approve']);

        $response = $this->get('/admin/payout-accounts/'.$account->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/PayoutAccounts/Show')
            ->where('account.accountNumber', self::NUMBER)
            ->where('account.accountHolderName', 'Asha Holder')
            ->where('account.status', 'pending')
            ->where('account.updatedAt', $account->updated_at->toISOString())
            ->where('host.name', 'Asha Member')
            ->where('host.id', $account->user_id)
            ->missing('host.phoneNumber')
            ->has('history', 1)
            ->where('history.0.action', 'created')
            ->where('history.0.actor', 'Host')
            ->where('can.review', true)
            ->where('can.viewHost', false));
        $this->assertNoStore((string) $response->headers->get('Cache-Control'));

        $log = AdminAuditLog::query()->where('action', 'payout_accounts.viewed')->sole();
        $this->assertSame((string) $account->id, (string) $log->subject_id);
        $this->assertNoBankValues((string) json_encode($log->toArray()));
    }

    public function test_the_phone_is_shown_with_the_contact_permission(): void
    {
        $account = $this->account(phone: '+919876543210');
        $this->loginWithPermissions(['withdrawals.review', 'withdrawals.approve', 'users.contact.view']);

        $this->get('/admin/payout-accounts/'.$account->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('host.phoneNumber', '+919876543210'));
    }

    public function test_review_through_the_existing_endpoint_is_reflected_on_the_detail(): void
    {
        $account = $this->account();
        $admin = $this->loginAs('finance-manager');
        $detail = '/admin/payout-accounts/'.$account->id;
        $action = '/admin/users/'.$account->user_id.'/payout-account/verification';
        $stale = $account->updated_at->toISOString();

        $this->travel(1)->minutes();
        $this->from($detail)->patch($action, ['verification_status' => 'verified', 'expected_updated_at' => $stale, 'reason' => 'Passbook checked.'])
            ->assertRedirect($detail)->assertSessionHasNoErrors();
        $this->assertSame('verified', $account->fresh()->verification_status);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'payout_accounts.verified')->count());
        $this->get($detail)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('account.status', 'verified')
            ->where('account.verifiedBy', $admin->name)
            ->where('history.0.action', 'verified')
            ->where('history.0.actor', $admin->name)
            ->where('history.0.reason', 'Passbook checked.'));

        $this->from($detail)->patch($action, ['verification_status' => 'pending', 'expected_updated_at' => $stale, 'reason' => 'Old page.'])
            ->assertSessionHasErrors('expected_updated_at');
        $this->assertSame('verified', $account->fresh()->verification_status);

        $this->travel(1)->minutes();
        $this->from($detail)->patch($action, ['verification_status' => 'pending', 'expected_updated_at' => $account->fresh()->updated_at->toISOString(), 'reason' => 'Name mismatch.'])
            ->assertSessionHasNoErrors();
        $this->get($detail)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('account.status', 'pending')
            ->where('account.verifiedAt', null)
            ->where('account.verifiedBy', null)
            ->has('history', 2)
            ->where('history.0.action', 'unverified'));
    }

    public function test_a_deleted_host_account_still_renders_without_actions(): void
    {
        $account = $this->account();
        $account->user->forceFill(['status' => User::STATUS_DELETED, 'name' => 'Deleted user', 'phone_number' => null])->save();
        $this->loginAs('finance-manager');

        $this->get('/admin/payout-accounts')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('accounts.data', 0)
            ->where('counts', ['all' => 1, 'pending' => 0, 'verified' => 0]));
        $this->get('/admin/payout-accounts?status=all')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('accounts.data.0.hostName', null)
            ->where('accounts.data.0.hostDeleted', true));
        $this->get('/admin/payout-accounts/'.$account->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('host.deleted', true)
            ->where('host.name', null)
            ->where('can.review', false));
    }

    public function test_a_missing_account_is_not_found_and_reveals_nothing_to_outsiders(): void
    {
        $this->account();
        $this->get('/admin/payout-accounts/999999')->assertRedirect('/admin/login');

        $this->loginWithPermissions(['withdrawals.review']);
        $this->get('/admin/payout-accounts/999999')->assertForbidden();

        $this->loginAs('finance-manager');
        $this->get('/admin/payout-accounts/999999')->assertNotFound();
        $this->get('/admin/payout-accounts/abc')->assertNotFound();
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'payout_accounts.viewed')->count());
    }

    public function test_the_detail_shows_host_state_and_newest_history_first(): void
    {
        $account = $this->account();
        $account->user->forceFill(['is_verified' => true, 'is_paid_host' => true])->save();
        $other = $this->account();
        foreach ([[$account, 'created', 2], [$account, 'verified', 1], [$other, 'created', 0]] as [$owner, $action, $hoursAgo]) {
            DB::table('host_payout_account_audits')->insert([
                'host_payout_account_id' => $owner->id, 'user_id' => $owner->user_id, 'action' => $action,
                'changed_fields' => json_encode(['bank_name']), 'created_at' => now()->subHours($hoursAgo),
            ]);
        }
        $this->loginAs('finance-manager');

        $this->get('/admin/payout-accounts/'.$account->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('account.bankName', 'Secret Bank')
            ->where('account.ifscCode', 'ABCD0123456')
            ->where('host.status', 'active')
            ->where('host.isVerified', true)
            ->where('host.isPaidHost', true)
            ->has('host.accountType')
            ->has('history', 2)
            ->where('history.0.action', 'verified')
            // A reviewer's decision whose administrator row is gone is never attributed to the host.
            ->where('history.0.actor', 'Removed administrator')
            ->where('history.1.actor', 'Host'));
    }

    public function test_a_deleted_host_cannot_be_reviewed_and_no_phone_leaks_to_the_list(): void
    {
        $account = $this->account();
        $this->loginAs('finance-manager');

        $list = $this->get('/admin/payout-accounts')->assertOk();
        $this->assertStringNotContainsString('9876543210', (string) json_encode($list->viewData('page')['props']['accounts']));

        $account->user->forceFill(['status' => User::STATUS_DELETED])->save();
        $this->patch('/admin/users/'.$account->user_id.'/payout-account/verification', [
            'verification_status' => 'verified', 'expected_updated_at' => $account->updated_at->toISOString(), 'reason' => 'Passbook checked.',
        ]);
        $this->assertSame('pending', $account->fresh()->verification_status);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'payout_accounts.verified')->count());
    }

    public function test_a_non_string_filter_is_rejected_and_an_empty_one_means_pending(): void
    {
        $this->loginAs('finance-manager');

        $this->get('/admin/payout-accounts?status[]=all')->assertRedirect()->assertSessionHasErrors('status');
        $this->get('/admin/payout-accounts?status=')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.status', 'pending')
            ->has('accounts.data', 0));
    }

    public function test_the_submitted_date_is_the_hosts_latest_save_and_orders_the_list(): void
    {
        $this->travelTo(now()->startOfSecond()->subDays(10));
        $older = $this->account();
        $unrecorded = $this->account();
        $this->travel(1)->days();
        $newer = $this->account();
        $base = now();
        $audit = fn (HostPayoutAccount $account, string $action, int $days) => DB::table('host_payout_account_audits')->insert([
            'host_payout_account_id' => $account->id, 'user_id' => $account->user_id, 'action' => $action,
            'changed_fields' => json_encode([]), 'created_at' => $base->copy()->addDays($days),
        ]);
        $audit($newer, 'created', 0);
        $audit($older, 'created', 0);
        $audit($older, 'updated', 2);
        // A decision whose administrator was removed has no admin id but is not a submission.
        $audit($older, 'unverified', 5);
        $older->forceFill(['updated_at' => $base->copy()->addDays(6)])->save();
        $this->travelBack();
        $this->loginAs('finance-manager');

        $this->get('/admin/payout-accounts')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('accounts.data.0.id', $older->id)
            ->where('accounts.data.0.submittedAt', $base->copy()->addDays(2)->toISOString())
            ->where('accounts.data.1.id', $newer->id)
            ->where('accounts.data.2.id', $unrecorded->id)
            ->where('accounts.data.2.submittedAt', $unrecorded->created_at->toISOString()));
    }

    private function account(string $status = 'pending', string $number = self::NUMBER, ?string $phone = null): HostPayoutAccount
    {
        return HostPayoutAccount::query()->forceCreate([
            'user_id' => $this->member(phone: $phone)->id, 'account_holder_name' => 'Asha Holder', 'bank_name' => 'Secret Bank', 'account_number' => $number,
            'account_number_last4' => substr($number, -4), 'ifsc_code' => 'ABCD0123456', 'verification_status' => $status,
            'verified_at' => $status === 'verified' ? now() : null,
        ]);
    }

    private function assertNoStore(string $cacheControl): void
    {
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    private function assertNoBankValues(string $json): void
    {
        foreach ([self::NUMBER, '111122223333', 'Asha Holder', 'Secret Bank', 'ABCD0123456'] as $value) {
            $this->assertStringNotContainsString($value, $json);
        }
    }
}
