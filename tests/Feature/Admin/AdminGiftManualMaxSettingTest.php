<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\CoinRevenueSettingRevision;
use App\Services\Calls\GiftAmountPolicy;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** The admin-editable maximum gift (`gifts.manual_max_coins`): validation, audit, permission and effect. */
final class AdminGiftManualMaxSettingTest extends TestCase
{
    use AdminFinanceFixtures;
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        config(['call_gifts.manual_max_coins' => 1000]);
        $this->seed(AdminAccessSeeder::class);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + ['manual_max_coins' => 120, 'per_sender_coins' => 2000, 'per_pair_coins' => 1000, 'reason' => 'Lower the maximum gift'];
    }

    public function test_the_page_shows_the_effective_maximum_and_its_default(): void
    {
        $this->loginAs('finance-manager');

        $this->get('/admin/gifts')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('caps.manualMax', 1000)
            ->where('caps.defaults.manualMax', 1000)
            ->where('caps.manualMaxCeiling', GiftAmountPolicy::MANUAL_MAX_CEILING));
    }

    public function test_saving_records_a_revision_an_audit_row_and_changes_the_effective_value(): void
    {
        $admin = $this->loginAs('finance-manager');

        $this->patch('/admin/gifts/settings', $this->payload())->assertRedirect();

        $revision = CoinRevenueSettingRevision::query()->where('setting_key', GiftAmountPolicy::KEY_MANUAL_MAX)->sole();
        $this->assertSame('120', $revision->setting_value);
        $this->assertSame('integer', $revision->data_type);
        $this->assertSame($admin->id, $revision->updated_by_admin_id);
        $this->assertSame('Lower the maximum gift', $revision->change_reason);
        $this->assertSame(120, app(GiftAmountPolicy::class)->manualMax());

        $audit = AdminAuditLog::query()->where('action', 'gifts.caps_updated')->sole();
        $this->assertSame(1000, $audit->before_values['manual_max_coins']);
        $this->assertSame(120, $audit->after_values['manual_max_coins']);
        $this->assertSame($revision->id, $audit->after_values['manual_max_revision_id']);

        $this->get('/admin/gifts')->assertInertia(fn (Assert $page) => $page
            ->where('caps.manualMax', 120)
            ->where('caps.history.0.key', 'manual_max')->where('caps.history.0.value', 120));
    }

    public function test_a_caps_only_save_without_the_field_leaves_the_maximum_alone(): void
    {
        $this->loginAs('finance-manager');

        $this->patch('/admin/gifts/settings', ['per_sender_coins' => 3000, 'per_pair_coins' => 1500, 'reason' => 'Raise the caps only'])->assertRedirect();

        $this->assertSame(0, CoinRevenueSettingRevision::query()->where('setting_key', GiftAmountPolicy::KEY_MANUAL_MAX)->count());
        $this->assertSame(1000, app(GiftAmountPolicy::class)->manualMax());
    }

    public function test_an_unchanged_maximum_is_not_recorded_again(): void
    {
        $this->loginAs('finance-manager');

        $this->patch('/admin/gifts/settings', $this->payload(['manual_max_coins' => 1000]))->assertRedirect();

        $this->assertSame(0, CoinRevenueSettingRevision::query()->where('setting_key', GiftAmountPolicy::KEY_MANUAL_MAX)->count());
    }

    public function test_invalid_values_are_refused(): void
    {
        $this->loginAs('finance-manager');

        foreach ([49, 0, -5, 10001, 'abc', 80.5, ''] as $bad) {
            $this->patch('/admin/gifts/settings', $this->payload(['manual_max_coins' => $bad]))->assertSessionHasErrors('manual_max_coins');
        }
        $this->assertSame(0, CoinRevenueSettingRevision::query()->where('category', 'call_gifts')->count());
        $this->assertSame(1000, app(GiftAmountPolicy::class)->manualMax());
    }

    public function test_the_range_edges_are_accepted(): void
    {
        $this->loginAs('finance-manager');

        foreach ([50, 10000] as $edge) {
            $this->patch('/admin/gifts/settings', $this->payload(['manual_max_coins' => $edge]))->assertSessionHasNoErrors();
            $this->assertSame($edge, app(GiftAmountPolicy::class)->manualMax());
        }
    }

    public function test_it_needs_the_gift_settings_permission(): void
    {
        $this->loginWithPermissions(['gifts.view']);

        $this->patch('/admin/gifts/settings', $this->payload())->assertForbidden();
        $this->assertSame(1000, app(GiftAmountPolicy::class)->manualMax());
    }
}
