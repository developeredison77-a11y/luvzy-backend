<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallRating;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Wallet\MemberWalletService;
use Closure;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** "Load more" on every listing of the admin member page: same items, same order, permission and gender rules. */
final class AdminUserListingsTest extends TestCase
{
    use RefreshDatabase;

    private int $counter = 0;

    private int $planId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AdminAccessSeeder::class, HostCallPlanSeeder::class]);
        $this->planId = (int) DB::table('host_call_plans')->where('slug', 'friendly')->value('id');
    }

    /**
     * Every listing: gender it shows for, initial size, the field that identifies an item, how a row is seeded
     * (row 1 is the newest) and where the initial props carry the items.
     *
     * @return array<string, array{type: string, size: int, key: string, seed: Closure, items: string, hasMore: string|null, newestLast: bool}>
     */
    private function lists(): array
    {
        $at = static fn (int $i): Carbon => Carbon::parse('2026-12-01 12:00:00')->subMinutes($i);

        return [
            'status-history' => ['type' => 'girl', 'size' => 10, 'key' => 'reason', 'items' => 'user.statusHistory', 'hasMore' => 'user.statusHistoryHasMore', 'newestLast' => false,
                'seed' => function (User $u, int $i) use ($at): string {
                    DB::table('user_status_histories')->insert(['user_id' => $u->id, 'admin_user_id' => null, 'from_status' => 'active', 'to_status' => 'suspended', 'reason' => 'reason-'.$i, 'created_at' => $at($i)]);

                    return 'reason-'.$i;
                }],
            'presence-history' => ['type' => 'girl', 'size' => 20, 'key' => 'source', 'items' => 'details.account.presenceHistory', 'hasMore' => 'details.account.presenceHistoryHasMore', 'newestLast' => false,
                'seed' => function (User $u, int $i) use ($at): string {
                    DB::table('member_presence_changes')->insert(['user_id' => $u->id, 'from_status' => 'online', 'to_status' => 'offline', 'source' => 'src-'.$i, 'admin_user_id' => null, 'created_at' => $at($i)]);

                    return 'src-'.$i;
                }],
            'plan-history' => ['type' => 'girl', 'size' => 5, 'key' => 'name', 'items' => 'details.communication.planHistory', 'hasMore' => 'details.communication.planHistoryHasMore', 'newestLast' => false,
                'seed' => function (User $u, int $i) use ($at): string {
                    DB::table('host_call_plan_selections')->insert([
                        'host_user_id' => $u->id, 'host_call_plan_id' => $this->planId, 'plan_name' => 'Plan '.$i, 'plan_slug' => 'plan-'.$i,
                        'chat_message_limit' => 5, 'chat_coins_per_package' => 10, 'audio_coins_per_minute' => 10, 'video_coins_per_minute' => 20,
                        'commission_percentage' => 50, 'selected_at' => $at($i),
                    ]);

                    return 'Plan '.$i;
                }],
            'wallet' => ['type' => 'girl', 'size' => 5, 'key' => 'id', 'items' => 'details.wallet.recent', 'hasMore' => 'details.wallet.recentHasMore', 'newestLast' => false,
                'seed' => function (User $u, int $i) use ($at): int {
                    $wallet = (int) DB::table('wallet_accounts')->where('user_id', $u->id)->value('id');

                    return (int) DB::table('wallet_ledger_entries')->insertGetId([
                        'wallet_account_id' => $wallet, 'direction' => 'credit', 'units' => $i, 'balance_after' => $i, 'idempotency_key' => 'led-'.$u->id.'-'.$i,
                        'reference_type' => 'test', 'reference_id' => (string) $i, 'reason' => 'Entry '.$i, 'created_at' => $at($i),
                    ]);
                }],
            'payments' => ['type' => 'boy', 'size' => 5, 'key' => 'id', 'items' => 'details.payments.recent', 'hasMore' => 'details.payments.recentHasMore', 'newestLast' => false,
                'seed' => fn (User $u, int $i): int => (int) DB::table('coin_purchases')->insertGetId([
                    'user_id' => $u->id, 'package_name' => 'Pack', 'package_code' => 'pack', 'coin_amount' => 100, 'total_coins' => 100, 'amount_minor' => 9900,
                    'idempotency_key' => 'pur-'.$i, 'status' => 'paid', 'created_at' => $at($i), 'updated_at' => $at($i),
                ])],
            'withdrawals' => ['type' => 'girl', 'size' => 5, 'key' => 'id', 'items' => 'details.withdrawals.recent', 'hasMore' => 'details.withdrawals.recentHasMore', 'newestLast' => false,
                'seed' => fn (User $u, int $i): int => (int) DB::table('withdrawal_requests')->insertGetId([
                    'request_reference' => (string) Str::uuid(), 'user_id' => $u->id, 'amount_minor' => 10000 + $i, 'requested_at' => $at($i), 'created_at' => $at($i), 'updated_at' => $at($i),
                ])],
            'calls' => ['type' => 'girl', 'size' => 5, 'key' => 'id', 'items' => 'details.calls.recent', 'hasMore' => 'details.calls.recentHasMore', 'newestLast' => false,
                'seed' => fn (User $u, int $i): int => $this->seedCall($u, $at($i))],
            'ratings' => ['type' => 'girl', 'size' => 10, 'key' => 'id', 'items' => 'ratingList.data', 'hasMore' => null, 'newestLast' => true,
                'seed' => function (User $u, int $i) use ($at): int {
                    $call = $this->seedCall($u, $at($i));

                    return (int) CallRating::query()->create([
                        'call_session_id' => $call, 'rater_user_id' => DB::table('call_sessions')->where('id', $call)->value('caller_id'), 'rated_user_id' => $u->id,
                        'stars' => ($i % 5) + 1, 'comment' => 'Comment '.$i, 'skipped' => false,
                    ])->id;
                }],
            'stories' => ['type' => 'girl', 'size' => 5, 'key' => 'id', 'items' => 'details.stories.recent', 'hasMore' => 'details.stories.recentHasMore', 'newestLast' => false,
                'seed' => fn (User $u, int $i): int => (int) DB::table('stories')->insertGetId([
                    'user_id' => $u->id, 'media_type' => 'image', 'status' => 'active', 'created_at' => $at($i), 'updated_at' => $at($i),
                ])],
            'reports' => ['type' => 'girl', 'size' => 5, 'key' => 'id', 'items' => 'details.reports.recent', 'hasMore' => 'details.reports.recentHasMore', 'newestLast' => false,
                'seed' => fn (User $u, int $i): int => (int) DB::table('user_reports')->insertGetId([
                    'reporter_user_id' => null, 'reported_user_id' => $u->id, 'category' => 'spam', 'created_at' => $at($i), 'updated_at' => $at($i),
                ])],
            'spotlight' => ['type' => 'boy', 'size' => 5, 'key' => 'id', 'items' => 'details.spotlight.recent', 'hasMore' => 'details.spotlight.recentHasMore', 'newestLast' => false,
                'seed' => fn (User $u, int $i): int => (int) DB::table('spotlight_bookings')->insertGetId([
                    'reference' => 'SPT-'.$u->id.'-'.$i, 'user_id' => $u->id, 'user_name_snapshot' => 'Name', 'gender_category' => 'boy', 'idempotency_key' => 'spot-'.$i,
                    'package_code' => 'day', 'day_count' => 1, 'coins_charged' => 100, 'pricing_snapshot' => '{}', 'debit_ledger_key' => 'spot-debit-'.$u->id.'-'.$i,
                    'created_at' => $at($i), 'updated_at' => $at($i),
                ])],
        ];
    }

    public function test_every_listing_loads_more_in_order_without_overlap_or_gaps(): void
    {
        $this->loginAs('super-admin');

        foreach ($this->lists() as $name => $list) {
            $subject = $this->member($list['type']);
            $total = $list['size'] + 45;
            $markers = [];
            for ($i = 1; $i <= $total; $i++) {
                $markers[] = ($list['seed'])($subject, $i);
            }
            if ($list['newestLast']) {
                $markers = array_reverse($markers);
            }

            $page = $this->get('/admin/users/'.$subject->id)->assertOk()->viewData('page')['props'];
            $initial = data_get($page, $list['items']);
            $this->assertCount($list['size'], $initial, $name.' initial size');
            $this->assertSame(array_slice($markers, 0, $list['size']), array_column($initial, $list['key']), $name.' initial order');
            $this->assertTrue($list['hasMore'] === null ? data_get($page, 'ratingList.current_page') < data_get($page, 'ratingList.last_page') : data_get($page, $list['hasMore']), $name.' initial hasMore');

            // Page 1 of the endpoint repeats the initial rows with the very same shape (and nothing more).
            $first = $this->get($this->url($subject, $name, 0))->assertOk()->json();
            $this->assertSame($initial, array_slice($first['data'], 0, $list['size']), $name.' shape matches the initial props');

            $seen = $list['size'];
            $loads = 0;
            do {
                $response = $this->get($this->url($subject, $name, $seen))->assertOk()->json();
                $this->assertSame(['data', 'hasMore'], array_keys($response));
                $this->assertSame(array_slice($markers, $seen, 20), array_column($response['data'], $list['key']), $name.' continues at '.$seen);
                $seen += count($response['data']);
                $loads++;
                $this->assertSame($seen < $total, $response['hasMore'], $name.' hasMore at '.$seen);
            } while ($response['hasMore'] && $loads < 10);

            $this->assertSame($total, $seen, $name.' loaded everything');
            $this->assertSame(3, $loads, $name.' took 20 + 20 + the rest');
            // Past the end: empty, nothing more.
            $this->get($this->url($subject, $name, $total))->assertOk()->assertExactJson(['data' => [], 'hasMore' => false]);
        }
    }

    public function test_the_initial_has_more_flags_are_exact_at_the_page_boundary(): void
    {
        $this->loginAs('super-admin');

        foreach ($this->lists() as $name => $list) {
            foreach ([$list['size'] => false, $list['size'] + 1 => true] as $rows => $expected) {
                $subject = $this->member($list['type']);
                for ($i = 1; $i <= $rows; $i++) {
                    ($list['seed'])($subject, $i);
                }
                $page = $this->get('/admin/users/'.$subject->id)->assertOk()->viewData('page')['props'];
                $this->assertCount($list['size'], data_get($page, $list['items']), $name.' '.$rows);
                $flag = $list['hasMore'] === null ? data_get($page, 'ratingList.current_page') < data_get($page, 'ratingList.last_page') : data_get($page, $list['hasMore']);
                $this->assertSame($expected, $flag, $name.' hasMore with '.$rows.' rows');
            }
        }
    }

    public function test_the_ratings_table_always_opens_on_the_first_page_of_ten(): void
    {
        $this->loginAs('super-admin');
        $girl = $this->member('girl');
        $list = $this->lists()['ratings'];
        for ($i = 1; $i <= 12; $i++) {
            ($list['seed'])($girl, $i);
        }

        $this->get('/admin/users/'.$girl->id.'?ratings_page=2&ratings_per_page=50')->assertOk()->assertInertia(fn ($page) => $page
            ->where('ratingList.current_page', 1)
            ->where('ratingList.per_page', 10)
            ->where('ratingList.total', 12)
            ->has('ratingList.data', 10));
    }

    public function test_an_admin_without_the_section_permission_gets_403(): void
    {
        // Operations has no wallets.view, payments.view, withdrawals.review or stories.view.
        $this->loginAs('operations-admin');
        $girl = $this->member('girl');
        $boy = $this->member('boy');
        $this->get($this->url($girl, 'wallet', 0))->assertForbidden();
        $this->get($this->url($boy, 'payments', 0))->assertForbidden();
        $this->get($this->url($girl, 'withdrawals', 0))->assertForbidden();
        $this->get($this->url($girl, 'stories', 0))->assertForbidden();
        // It does have these.
        $this->get($this->url($girl, 'calls', 0))->assertOk();
        $this->get($this->url($girl, 'ratings', 0))->assertOk();
        $this->get($this->url($girl, 'reports', 0))->assertOk();
        $this->get($this->url($boy, 'spotlight', 0))->assertOk();
        $this->get($this->url($girl, 'status-history', 0))->assertOk();
        $this->get($this->url($girl, 'presence-history', 0))->assertOk();
        $this->get($this->url($girl, 'plan-history', 0))->assertOk();
    }

    public function test_an_admin_with_only_users_view_cannot_load_the_permissioned_lists(): void
    {
        $this->loginAs('customer-support');
        $girl = $this->member('girl');
        $boy = $this->member('boy');
        foreach (['wallet', 'withdrawals', 'calls', 'ratings', 'stories', 'reports'] as $name) {
            $this->get($this->url($girl, $name, 0))->assertForbidden();
        }
        $this->get($this->url($boy, 'payments', 0))->assertForbidden();
        $this->get($this->url($boy, 'spotlight', 0))->assertForbidden();
        $this->get($this->url($girl, 'status-history', 0))->assertOk();
    }

    public function test_an_admin_without_users_view_cannot_use_the_endpoint(): void
    {
        $this->loginAs('finance-manager');
        $this->get($this->url($this->member('girl'), 'wallet', 0))->assertForbidden();
    }

    public function test_a_guest_is_redirected_to_sign_in(): void
    {
        $this->get($this->url($this->member('girl'), 'wallet', 0))->assertRedirect();
    }

    public function test_a_list_for_the_other_gender_or_an_unknown_list_is_404(): void
    {
        $this->loginAs('super-admin');
        $girl = $this->member('girl');
        $boy = $this->member('boy');
        $this->get($this->url($boy, 'plan-history', 0))->assertNotFound();
        $this->get($this->url($boy, 'withdrawals', 0))->assertNotFound();
        $this->get($this->url($boy, 'ratings', 0))->assertNotFound();
        $this->get($this->url($girl, 'payments', 0))->assertNotFound();
        $this->get($this->url($girl, 'spotlight', 0))->assertNotFound();
        $this->get($this->url($girl, 'secrets', 0))->assertNotFound();
        $this->get('/admin/users/999999/listings/wallet?offset=0')->assertNotFound();
        $this->get('/admin/users/abc/listings/wallet?offset=0')->assertNotFound();
    }

    public function test_an_invalid_offset_is_a_422_json_error(): void
    {
        $this->loginAs('super-admin');
        $girl = $this->member('girl');
        foreach (['-1', 'abc', '100001', '1.5'] as $offset) {
            $this->getJson('/admin/users/'.$girl->id.'/listings/wallet?offset='.$offset)->assertStatus(422)->assertJsonValidationErrors('offset');
        }
        $this->getJson('/admin/users/'.$girl->id.'/listings/wallet?offset=100000')->assertOk();
        $this->getJson('/admin/users/'.$girl->id.'/listings/wallet')->assertOk()->assertJson(['hasMore' => false]);
    }

    private function url(User $user, string $list, int $offset): string
    {
        return '/admin/users/'.$user->id.'/listings/'.$list.'?offset='.$offset;
    }

    private function seedCall(User $callee, Carbon $at): int
    {
        $caller = $this->member('boy');

        return (int) DB::table('call_sessions')->insertGetId([
            'caller_id' => $caller->id, 'callee_id' => $callee->id, 'type' => 'video', 'mode' => 'paid', 'status' => 'ended',
            'channel_name' => 'ch-'.Str::random(12), 'idempotency_key' => 'call-'.Str::random(12),
            'rate_coins_per_minute' => 40, 'is_billable' => true, 'billed_minutes' => 1, 'coins_charged' => 40, 'host_earnings_paise' => 100,
            'answered_at' => $at, 'ended_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function member(string $type): User
    {
        $n = ++$this->counter;
        $user = User::factory()->create(['name' => ucfirst($type).' '.$n, 'email' => null]);
        $user->forceFill([
            'phone_number' => ($type === 'girl' ? '+91700001' : '+91800001').str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'phone_verified_at' => now(), 'is_verified' => true, 'presence_status' => 'online',
        ])->save();
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => $type, 'date_of_birth' => '2000-05-10', 'city' => 'Kochi']);
        app(MemberWalletService::class)->coinWallet($user);

        return $user->refresh();
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Listings Admin',
            'email' => $roleSlug.'@user-listings.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
