<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\CoinRevenueSettingRevision;
use App\Models\Gift;
use App\Models\User;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Calls\GiftDailyCapService;
use App\Services\Wallet\RevenueShareCalculator;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Admin Gifts module: list, filters, totals, daily cap settings and CSV export. Time is frozen at 12:00 IST. */
final class AdminGiftsTest extends TestCase
{
    use AdminFinanceFixtures;
    use CallFixtures;
    use RefreshDatabase;

    private int $keySequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        $this->seed(AdminAccessSeeder::class);
    }

    /** Drops the admin session and guard so the next request is an ordinary app user request. */
    private function userContext(): void
    {
        $this->flushSession();
        Auth::forgetGuards();
        Auth::shouldUse('web');
    }

    /** A member with a unique phone number (the shared fixture reuses one number by default). */
    private function who(string $name, ?string $unused = null): User
    {
        return $this->member($name, '+9190000'.str_pad((string) (++$this->keySequence), 5, '0', STR_PAD_LEFT));
    }

    /** The admin routes switch the default guard to admin; the app API needs the user guard back. */
    private function api(User $as): static
    {
        $this->userContext();

        return $this->actingAs($as);
    }

    /** @param array<string, mixed> $callAttributes */
    private function gift(User $sender, User $recipient, int $coins, int $hostPaise = 0, ?Carbon $at = null, bool $fromRequest = false, array $callAttributes = []): CallGift
    {
        $call = $this->callSession($sender, $recipient, $callAttributes);
        $requestId = null;
        if ($fromRequest) {
            $requestId = CallGiftRequest::query()->forceCreate([
                'call_session_id' => $call->id, 'requested_by_user_id' => $recipient->id, 'coins' => $coins,
                'status' => 'accepted', 'expires_at' => now()->addMinute(),
            ])->id;
        }

        return CallGift::query()->forceCreate([
            'call_session_id' => $call->id, 'sender_user_id' => $sender->id, 'recipient_user_id' => $recipient->id,
            'call_gift_request_id' => $requestId, 'coins' => $coins, 'host_paise' => $hostPaise,
            'idempotency_key' => 'admin-gift-'.(++$this->keySequence), 'created_at' => $at ?? now(),
        ]);
    }

    /** @return list<int> */
    private function listedIds(string $query = ''): array
    {
        $ids = [];
        $this->get('/admin/gifts'.$query)->assertOk()->assertInertia(function (Assert $page) use (&$ids): void {
            $ids = array_column($page->toArray()['props']['gifts']['data'], 'id');
        });

        return $ids;
    }

    private function settingsPayload(array $overrides = []): array
    {
        return $overrides + ['per_sender_coins' => 3000, 'per_pair_coins' => 1500, 'reason' => 'Raise the caps for the festival week'];
    }

    public function test_routes_are_forbidden_without_the_gifts_permissions(): void
    {
        $this->loginAs('customer-support');
        $this->get('/admin/gifts')->assertForbidden();
        $this->post('/admin/gifts/export', ['reason' => 'Monthly finance review'])->assertForbidden();
        $this->patch('/admin/gifts/settings', $this->settingsPayload())->assertForbidden();
    }

    public function test_viewer_without_manage_or_export_permission_cannot_save_or_export(): void
    {
        $this->loginWithPermissions(['gifts.view']);

        $this->get('/admin/gifts')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can.export', false)->where('can.manageCaps', false));
        $this->patch('/admin/gifts/settings', $this->settingsPayload())->assertForbidden();
        $this->post('/admin/gifts/export', ['reason' => 'Monthly finance review'])->assertForbidden();
        $this->assertSame(0, CoinRevenueSettingRevision::query()->where('category', 'call_gifts')->count());
    }

    public function test_settings_and_export_need_a_recent_mfa_check(): void
    {
        foreach (['admin.gifts.settings', 'admin.gifts.export'] as $name) {
            $this->assertContains('admin.mfa.recent', Route::getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
        $this->assertContains('admin.permission:gifts.settings.manage', Route::getRoutes()->getByName('admin.gifts.settings')->gatherMiddleware());
        $this->assertContains('admin.permission:exports.create', Route::getRoutes()->getByName('admin.gifts.export')->gatherMiddleware());
    }

    public function test_list_is_newest_first_and_rows_carry_the_money_split(): void
    {
        $boy = $this->who('Boy One');
        $girl = $this->who('Girl One', '+919000000001');
        $old = $this->gift($boy, $girl, 100, 600, now()->subDays(2));
        $new = $this->gift($boy, $girl, 300, 1800, now()->subHour(), true);
        $mid = $this->gift($boy, $girl, 50, 300, now()->subDay());
        $this->loginAs('finance-manager');

        $this->assertSame([$new->id, $mid->id, $old->id], $this->listedIds());
        $this->get('/admin/gifts')->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Gifts/Index')
            ->where('gifts.data.0.id', $new->id)
            ->where('gifts.data.0.sender', ['id' => $boy->id, 'name' => 'Boy One'])
            ->where('gifts.data.0.recipient', ['id' => $girl->id, 'name' => 'Girl One'])
            ->where('gifts.data.0.callId', $new->call_session_id)
            ->where('gifts.data.0.coins', 300)
            ->where('gifts.data.0.hostPaise', 1800)
            ->where('gifts.data.0.grossPaise', 6000)
            ->where('gifts.data.0.platformPaise', 4200)
            ->where('gifts.data.0.fromRequest', true)
            ->where('gifts.data.0.requestId', $new->call_gift_request_id)
            ->where('gifts.data.1.fromRequest', false)
            ->where('gifts.data.1.requestId', null)
            ->where('can', ['export' => false, 'manageCaps' => true]));
    }

    public function test_filters_by_ist_date_sender_recipient_min_coins_and_source(): void
    {
        $boyA = $this->who('Alpha Boy');
        $boyB = $this->who('Bravo Boy');
        $girlA = $this->who('Anita Girl');
        $girlB = $this->who('Bina Girl');
        // 18:29:59 UTC is 23:59:59 IST on the 18th; 18:30:00 UTC is 00:00:00 IST on the 19th.
        $lateIst18 = $this->gift($boyA, $girlA, 100, 0, Carbon::parse('2026-11-18 18:29:59', 'UTC'));
        $earlyIst19 = $this->gift($boyB, $girlB, 500, 0, Carbon::parse('2026-11-18 18:30:00', 'UTC'), true);
        $endIst19 = $this->gift($boyA, $girlB, 200, 0, Carbon::parse('2026-11-19 18:29:59', 'UTC'));
        $startIst20 = $this->gift($boyA, $girlA, 50, 0, Carbon::parse('2026-11-19 18:30:00', 'UTC'));
        $this->loginAs('finance-manager');

        $this->assertEqualsCanonicalizing([$lateIst18->id], $this->listedIds('?from=2026-11-18&to=2026-11-18'));
        $this->assertEqualsCanonicalizing([$earlyIst19->id, $endIst19->id], $this->listedIds('?from=2026-11-19&to=2026-11-19'));
        $this->assertEqualsCanonicalizing([$startIst20->id], $this->listedIds('?from=2026-11-20'));
        $this->assertEqualsCanonicalizing([$lateIst18->id, $earlyIst19->id, $endIst19->id], $this->listedIds('?to=2026-11-19'));

        $this->assertEqualsCanonicalizing([$lateIst18->id, $endIst19->id, $startIst20->id], $this->listedIds('?sender=Alpha'));
        $this->assertEqualsCanonicalizing([$earlyIst19->id], $this->listedIds('?sender='.$boyB->id));
        $this->assertEqualsCanonicalizing([$earlyIst19->id, $endIst19->id], $this->listedIds('?recipient=Bina'));
        $this->assertEqualsCanonicalizing([$lateIst18->id, $startIst20->id], $this->listedIds('?recipient='.$girlA->id));
        $this->assertEqualsCanonicalizing([$earlyIst19->id, $endIst19->id], $this->listedIds('?min_coins=200'));
        $this->assertEqualsCanonicalizing([$earlyIst19->id], $this->listedIds('?source=request'));
        $this->assertEqualsCanonicalizing([$lateIst18->id, $endIst19->id, $startIst20->id], $this->listedIds('?source=direct'));
        $this->assertSame([], $this->listedIds('?sender=Alpha&recipient=Bina&min_coins=300'));
    }

    public function test_filter_validation_rejects_bad_ranges_and_values(): void
    {
        $this->loginAs('finance-manager');

        $this->get('/admin/gifts?from=2026-11-20&to=2026-11-19')->assertSessionHasErrors('to');
        $this->get('/admin/gifts?from=2025-01-01&to=2026-11-19')->assertSessionHasErrors('to');
        $this->get('/admin/gifts?source=bogus')->assertSessionHasErrors('source');
        $this->get('/admin/gifts?min_coins=-1')->assertSessionHasErrors('min_coins');
        $this->get('/admin/gifts?per_page=7')->assertSessionHasErrors('per_page');
        $this->get('/admin/gifts?from=2025-11-19&to=2026-11-19')->assertOk();
    }

    public function test_summary_totals_equal_the_rows_and_platform_is_gross_minus_host(): void
    {
        $boy = $this->who('Boy One');
        $girl = $this->who('Girl One', '+919000000001');
        $this->gift($boy, $girl, 100, 600);
        $this->gift($boy, $girl, 77, 29, null, false, ['coin_value_micro_inr' => 123457]);
        $this->gift($boy, $girl, 300, 1800, null, true);
        $this->loginAs('finance-manager');

        $summary = [];
        $rows = [];
        $this->get('/admin/gifts')->assertInertia(function (Assert $page) use (&$summary, &$rows): void {
            $props = $page->toArray()['props'];
            $summary = $props['summary'];
            $rows = $props['gifts']['data'];
        });

        $this->assertSame(3, $summary['count']);
        $this->assertSame(array_sum(array_column($rows, 'coins')), $summary['coins']);
        $this->assertSame(array_sum(array_column($rows, 'hostPaise')), $summary['hostPaise']);
        $this->assertSame(array_sum(array_column($rows, 'grossPaise')), $summary['grossPaise']);
        $this->assertSame(array_sum(array_column($rows, 'platformPaise')), $summary['platformPaise']);
        $this->assertSame($summary['grossPaise'] - $summary['hostPaise'], $summary['platformPaise']);
        // 100 x 20 = 2000, 77 x 0.123457 INR = 9.506189 INR -> 951 paise (half-up), 300 x 20 = 6000.
        $this->assertSame(2000 + 951 + 6000, $summary['grossPaise']);
        foreach ($rows as $row) {
            $this->assertSame($row['grossPaise'] - $row['hostPaise'], $row['platformPaise']);
        }

        $this->get('/admin/gifts?source=request')->assertInertia(fn (Assert $page) => $page
            ->where('summary.count', 1)->where('summary.coins', 300)->where('summary.grossPaise', 6000)->where('summary.platformPaise', 4200));
    }

    public function test_platform_share_matches_the_revenue_share_calculator(): void
    {
        $calculator = app(RevenueShareCalculator::class);
        $boy = $this->who('Boy One');
        $girl = $this->who('Girl One', '+919000000001');
        $cases = [[77, 123457, '30.00'], [1, 200000, '30.00'], [333, 333333, '37.50'], [50, 5, '30.00'], [1000, 199999, '12.34']];
        $ids = [];
        foreach ($cases as [$coins, $micro, $percent]) {
            $split = $calculator->split($coins, $percent, $micro);
            $gift = $this->gift($boy, $girl, $coins, $split->hostPaise, null, false, ['coin_value_micro_inr' => $micro, 'commission_percentage' => $percent]);
            $ids[$gift->id] = $split;
        }
        $this->loginAs('finance-manager');

        $this->get('/admin/gifts?per_page=25')->assertInertia(function (Assert $page) use ($ids): void {
            $rows = $page->toArray()['props']['gifts']['data'];
            $this->assertCount(count($ids), $rows);
            foreach ($rows as $row) {
                $split = $ids[$row['id']];
                $this->assertSame($split->grossPaise, $row['grossPaise']);
                $this->assertSame($split->companyPaise, $row['platformPaise']);
                $this->assertSame($split->hostPaise, $row['hostPaise']);
            }
        });
    }

    public function test_caps_props_show_current_values_defaults_and_history(): void
    {
        $this->loginAs('finance-manager');

        $this->get('/admin/gifts')->assertInertia(fn (Assert $page) => $page
            ->where('caps.perSender', 2000)->where('caps.perPair', 1000)
            ->where('caps.defaults', ['perSender' => 2000, 'perPair' => 1000])
            ->where('caps.lastChange', null)->where('caps.history', []));

        $this->patch('/admin/gifts/settings', $this->settingsPayload())->assertRedirect();

        $this->get('/admin/gifts')->assertInertia(fn (Assert $page) => $page
            ->where('caps.perSender', 3000)->where('caps.perPair', 1500)
            ->where('caps.defaults', ['perSender' => 2000, 'perPair' => 1000])
            ->where('caps.lastChange.by', 'Finance Operator finance-manager')
            ->where('caps.lastChange.reason', 'Raise the caps for the festival week')
            ->has('caps.lastChange.at')
            ->has('caps.history', 2)
            ->has('caps.history.0', fn (Assert $row) => $row->hasAll(['id', 'key', 'value', 'by', 'at', 'reason'])));
    }

    public function test_each_cap_must_cover_the_most_expensive_active_gift(): void
    {
        $this->loginAs('finance-manager');
        Gift::query()->delete();
        Gift::query()->create(['code' => 'cheap', 'name' => 'Cheap', 'coin_price' => 50, 'is_active' => true, 'display_order' => 0]);
        Gift::query()->create(['code' => 'dear', 'name' => 'Dear', 'coin_price' => 500, 'is_active' => true, 'display_order' => 1]);
        Gift::query()->create(['code' => 'retired', 'name' => 'Retired', 'coin_price' => 9000, 'is_active' => false, 'display_order' => 2]);

        // Per boy below the dearest active gift: refused with a clear message, nothing saved.
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_sender_coins' => 499, 'per_pair_coins' => 499]))
            ->assertSessionHasErrors(['per_sender_coins', 'per_pair_coins']);
        $this->assertStringContainsString('most expensive active gift (500 coins)', session('errors')->first('per_pair_coins'));
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_sender_coins' => 5000, 'per_pair_coins' => 499]))->assertSessionHasErrors('per_pair_coins')->assertSessionDoesntHaveErrors('per_sender_coins');
        $this->assertSame(0, CoinRevenueSettingRevision::query()->where('category', 'call_gifts')->count());

        // Exactly the dearest active gift is fine (the inactive 9000-coin gift does not count).
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_sender_coins' => 500, 'per_pair_coins' => 500]))->assertSessionHasNoErrors();
        $this->assertSame(['sender' => 500, 'pair' => 500], app(GiftDailyCapService::class)->caps());

        // Deactivating the dear gift frees the floor.
        Gift::query()->where('code', 'dear')->update(['is_active' => false]);
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_sender_coins' => 50, 'per_pair_coins' => 50]))->assertSessionHasNoErrors();
    }

    public function test_settings_validation_rejects_pair_above_sender_values_below_one_and_a_missing_reason(): void
    {
        $this->loginAs('finance-manager');

        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_sender_coins' => 1000, 'per_pair_coins' => 1001]))->assertSessionHasErrors('per_pair_coins');
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_sender_coins' => 0]))->assertSessionHasErrors('per_sender_coins');
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_pair_coins' => 0]))->assertSessionHasErrors('per_pair_coins');
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_sender_coins' => 0, 'per_pair_coins' => 0]))->assertSessionHasErrors(['per_sender_coins', 'per_pair_coins']);
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_sender_coins' => 1000001, 'per_pair_coins' => 1000]))->assertSessionHasErrors('per_sender_coins');
        $this->patch('/admin/gifts/settings', ['per_sender_coins' => 3000, 'per_pair_coins' => 1500])->assertSessionHasErrors('reason');
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['reason' => '']))->assertSessionHasErrors('reason');
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_pair_coins' => 3000]))->assertSessionHasNoErrors();

        $this->assertSame(2, CoinRevenueSettingRevision::query()->where('category', 'call_gifts')->count());
    }

    public function test_a_save_writes_two_revisions_and_one_audit_row_and_the_next_send_uses_the_new_caps(): void
    {
        $boy = $this->boy(6000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $admin = $this->loginAs('finance-manager');
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_sender_coins' => 1500, 'per_pair_coins' => 1200, 'reason' => 'First change']))->assertRedirect();
        $this->patch('/admin/gifts/settings', $this->settingsPayload(['per_sender_coins' => 3000, 'per_pair_coins' => 1500, 'reason' => 'Second change to the caps']))->assertRedirect();

        $revisions = CoinRevenueSettingRevision::query()->where('category', 'call_gifts')->orderBy('id')->get();
        $this->assertCount(4, $revisions);
        $latest = $revisions->slice(2)->values();
        $this->assertSame(GiftDailyCapService::KEY_SENDER, $latest[0]->setting_key);
        $this->assertSame(GiftDailyCapService::KEY_PAIR, $latest[1]->setting_key);
        $this->assertSame(['3000', '1500'], [$latest[0]->setting_value, $latest[1]->setting_value]);
        foreach ($latest as $revision) {
            $this->assertSame('integer', $revision->data_type);
            $this->assertTrue($revision->is_active);
            $this->assertSame($admin->id, $revision->updated_by_admin_id);
            $this->assertSame('Second change to the caps', $revision->change_reason);
            $this->assertTrue($revision->effective_from->lessThanOrEqualTo(now()));
        }

        $audits = AdminAuditLog::query()->where('action', 'gifts.caps_updated')->orderBy('id')->get();
        $this->assertCount(2, $audits);
        $this->assertSame($admin->id, $audits[1]->admin_user_id);
        $this->assertSame('succeeded', $audits[1]->result);
        $this->assertSame('Second change to the caps', $audits[1]->reason);
        $this->assertEquals(['per_sender_coins' => 1500, 'per_pair_coins' => 1200], $audits[1]->before_values);
        $this->assertSame(3000, $audits[1]->after_values['per_sender_coins']);
        $this->assertSame(1500, $audits[1]->after_values['per_pair_coins']);
        $this->assertEquals(['per_sender_coins' => 2000, 'per_pair_coins' => 1000], $audits[0]->before_values);
        // The audit names the two revisions it created, so concurrent saves can be chained.
        $this->assertSame($latest[0]->id, $audits[1]->after_values['sender_revision_id']);
        $this->assertSame($latest[1]->id, $audits[1]->after_values['pair_revision_id']);

        // The raised pair cap is honoured by the very next send; the default would have refused 1500.
        $this->api($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor(1500)->id, 'idempotency_key' => 'gift-key-0000001'])->assertOk();
        $this->api($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor(50)->id, 'idempotency_key' => 'gift-key-0000002'])
            ->assertStatus(422)->assertJsonPath('limit', 'pair_cap')->assertJsonPath('cap_coins', 1500);
    }

    public function test_a_lowered_cap_applies_to_the_next_send(): void
    {
        $boy = $this->boy(6000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $admin = $this->loginAs('finance-manager');
        // Saved directly: the settings form now refuses a cap below the dearest active gift, but caps stored before that rule still bind the send.
        $now = now();
        app(CoinRevenueSettingsService::class)->record(GiftDailyCapService::KEY_SENDER, GiftDailyCapService::CATEGORY, 500, 'integer', $now, true, $admin->id, 'legacy');
        app(CoinRevenueSettingsService::class)->record(GiftDailyCapService::KEY_PAIR, GiftDailyCapService::CATEGORY, 100, 'integer', $now, true, $admin->id, 'legacy');

        $this->api($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor(150)->id, 'idempotency_key' => 'gift-key-0000001'])
            ->assertStatus(422)->assertJsonPath('limit', 'pair_cap')->assertJsonPath('max_sendable', 100);
        $this->assertSame(0, CallGift::query()->count());
    }

    public function test_old_manual_maximum_revisions_stay_as_history_but_are_not_shown_or_read(): void
    {
        $admin = $this->loginAs('finance-manager');
        app(CoinRevenueSettingsService::class)->record('gifts.manual_max_coins', 'call_gifts', 60, 'integer', now(), true, $admin->id, 'old');

        $this->get('/admin/gifts')->assertInertia(fn (Assert $page) => $page
            ->where('caps.history', [])->where('caps.lastChange', null)->missing('caps.manualMax')->missing('caps.min'));
        $this->assertSame(1, CoinRevenueSettingRevision::query()->where('setting_key', 'gifts.manual_max_coins')->count());
    }

    public function test_export_writes_a_csv_with_headers_and_an_audit_row_and_neutralises_formulas(): void
    {
        $boy = $this->who('=HYPERLINK("http://evil.test")');
        $girl = $this->who('Girl One', '+919000000001');
        $gift = $this->gift($boy, $girl, 300, 1800, null, true);
        $this->gift($this->who('Other Boy'), $girl, 100, 600);
        $admin = $this->loginAs('super-admin');

        $response = $this->post('/admin/gifts/export', ['reason' => 'Monthly finance review', 'sender' => 'HYPERLINK']);
        $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $lines = preg_split('/\r\n/', trim($response->streamedContent()));

        $this->assertSame('id,created_at,sender_id,sender_name,recipient_id,recipient_name,call_id,gift_name,coins,host_paise,gross_paise,platform_paise,from_request,request_id', $lines[0]);
        $this->assertCount(2, $lines);
        $row = str_getcsv($lines[1], ',', '"', '\\');
        $this->assertSame((string) $gift->id, $row[0]);
        $this->assertSame("'=HYPERLINK(\"http://evil.test\")", $row[3]);
        $this->assertSame(['Coins gift', '300', '1800', '6000', '4200', 'yes', (string) $gift->call_gift_request_id], array_slice($row, 7));

        $audit = AdminAuditLog::query()->where('action', 'gifts.export')->sole();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertSame('Monthly finance review', $audit->reason);
        $this->assertSame(1, $audit->after_values['row_count']);
        $this->assertSame(['sender' => 'HYPERLINK'], $audit->after_values['filters']);
    }

    public function test_export_requires_a_reason_and_refuses_oversized_selections(): void
    {
        $girl = $this->who('Girl One', '+919000000001');
        $this->gift($this->who('Boy One'), $girl, 100);
        $this->loginAs('super-admin');

        $this->post('/admin/gifts/export', [])->assertSessionHasErrors('reason');
        $this->post('/admin/gifts/export', ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'gifts.export')->count());

        $session = CallSession::query()->first();
        $now = now();
        $rows = [];
        for ($i = 1; $i <= 10000; $i++) {
            $rows[] = [
                'call_session_id' => $session->id, 'sender_user_id' => $session->caller_id, 'recipient_user_id' => $session->callee_id,
                'call_gift_request_id' => null, 'coins' => 50, 'host_paise' => 0, 'idempotency_key' => 'bulk-'.$i, 'created_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('call_gifts')->insert($chunk);
        }
        $this->post('/admin/gifts/export', ['reason' => 'Monthly finance review'])->assertStatus(413);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'gifts.export')->count());
    }

    public function test_the_permission_migration_adds_and_removes_the_permissions_idempotently(): void
    {
        $migration = require database_path('migrations/2026_12_07_000001_add_gift_admin_permissions.php');
        $slugs = ['gifts.view', 'gifts.settings.manage'];
        $assigned = fn (string $role): array => DB::table('admin_permission_role')
            ->join('admin_permissions', 'admin_permissions.id', '=', 'admin_permission_role.admin_permission_id')
            ->join('admin_roles', 'admin_roles.id', '=', 'admin_permission_role.admin_role_id')
            ->where('admin_roles.slug', $role)->whereIn('admin_permissions.slug', $slugs)->pluck('admin_permissions.slug')->sort()->values()->all();

        $migration->down();
        $this->assertSame(0, AdminPermission::query()->whereIn('slug', $slugs)->count());
        $this->assertSame([], $assigned('super-admin'));

        $migration->up();
        $migration->up();
        $this->assertSame(2, AdminPermission::query()->whereIn('slug', $slugs)->count());
        $this->assertSame('View gift transactions', AdminPermission::query()->where('slug', 'gifts.view')->value('name'));
        $this->assertSame('finance', AdminPermission::query()->where('slug', 'gifts.settings.manage')->value('module'));
        $this->assertSame(['gifts.settings.manage', 'gifts.view'], $assigned('super-admin'));
        $this->assertSame(['gifts.settings.manage', 'gifts.view'], $assigned('finance-manager'));
        $this->assertSame([], $assigned('customer-support'));
        $this->assertSame([], $assigned('operations-admin'));

        $migration->down();
        $this->assertSame(0, AdminPermission::query()->whereIn('slug', $slugs)->count());
        $this->assertSame([], $assigned('finance-manager'));
    }

    public function test_the_seeder_grants_the_gift_permissions_to_super_admin_and_finance_manager_only(): void
    {
        $this->seed(AdminAccessSeeder::class);

        $roles = fn (string $slug): array => AdminRole::query()->where('slug', $slug)->firstOrFail()->permissions()->pluck('slug')->all();
        foreach (['super-admin', 'finance-manager'] as $slug) {
            $this->assertContains('gifts.view', $roles($slug));
            $this->assertContains('gifts.settings.manage', $roles($slug));
        }
        $this->assertNotContains('gifts.view', $roles('customer-support'));
        $this->assertNotContains('gifts.view', $roles('operations-admin'));
        $this->assertSame(1, AdminPermission::query()->where('slug', 'gifts.view')->count());
    }
}
