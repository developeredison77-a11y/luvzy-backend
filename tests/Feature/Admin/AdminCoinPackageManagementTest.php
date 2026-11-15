<?php

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CoinPackage;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminCoinPackageManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_finance_admin_can_create_and_update_packages_with_reasoned_audit(): void
    {
        $admin = $this->loginAs('finance-manager');
        $payload = [
            'code' => 'launch-pack',
            'name' => 'Launch pack',
            'coin_amount' => 250,
            'bonus_coins' => 25,
            'price_minor' => 4999,
            'is_active' => true,
            'available_from' => '2026-11-11',
            'available_until' => '2026-12-31',
            'display_order' => 3,
            'promotional_label' => 'Launch offer',
            'reason' => 'Approved launch package pricing for future checkout.',
        ];

        $this->post('/admin/coin-packages', $payload)->assertRedirect();
        $package = CoinPackage::query()->where('code', 'launch-pack')->firstOrFail();
        $this->assertSame(4999, $package->price_minor);
        $this->assertSame('INR', $package->currency_code);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'coin_packages.created',
            'subject_id' => (string) $package->id,
            'reason' => $payload['reason'],
        ]);

        $this->patch('/admin/coin-packages/'.$package->id, [
            ...$payload,
            'price_minor' => 5999,
            'is_active' => false,
            'reason' => 'Pause launch pricing while finance reviews the promotion.',
        ])->assertRedirect();

        $this->assertSame(5999, $package->fresh()->price_minor);
        $this->assertFalse($package->fresh()->is_active);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'coin_packages.updated',
            'before_values->price_minor' => 4999,
            'after_values->price_minor' => 5999,
        ]);
    }

    public function test_package_terms_require_valid_values_and_finance_permission(): void
    {
        $this->loginAs('finance-manager');
        $this->post('/admin/coin-packages', [
            'code' => 'Bad Code',
            'name' => 'Bad package',
            'coin_amount' => 0,
            'bonus_coins' => 0,
            'price_minor' => 0,
            'is_active' => true,
            'available_from' => '2026-12-31',
            'available_until' => '2026-11-01',
            'display_order' => 1,
            'reason' => 'Not valid package terms.',
        ])->assertSessionHasErrors(['code', 'coin_amount', 'price_minor', 'available_until']);
        $this->assertDatabaseCount('coin_packages', 0);

        $this->loginAs('customer-support');
        $this->get('/admin/coin-packages')->assertForbidden();
    }

    public function test_package_analytics_count_current_availability_and_exact_date_buckets(): void
    {
        Carbon::setTestNow('2026-11-10 12:00:00');
        $this->loginAs('finance-manager');

        foreach ([
            ['available', true, '2026-11-10', '2026-11-10', '2026-11-10 01:00:00'],
            ['scheduled', true, '2026-11-11', '2026-12-01', '2026-11-10 02:00:00'],
            ['expired', true, '2026-11-01', '2026-11-09', '2026-11-10 03:00:00'],
            ['disabled', false, null, null, '2026-11-10 04:00:00'],
            ['unbounded', true, null, null, '2026-11-10 05:00:00'],
            ['outside-range', true, null, null, '2026-11-09 23:59:59'],
        ] as [$code, $enabled, $availableFrom, $availableUntil, $createdAt]) {
            $package = CoinPackage::query()->create([
                'code' => $code,
                'name' => ucfirst($code),
                'coin_amount' => 100,
                'bonus_coins' => 0,
                'price_minor' => 2000,
                'currency_code' => 'INR',
                'is_active' => $enabled,
                'available_from' => $availableFrom,
                'available_until' => $availableUntil,
                'display_order' => 1,
            ]);
            DB::table('coin_packages')->where('id', $package->id)->update(['created_at' => $createdAt, 'updated_at' => $createdAt]);
        }

        $this->assertSame('2026-11-09 23:59:59', CoinPackage::query()->where('code', 'outside-range')->value('created_at')->toDateTimeString());

        $this->get('/admin/coin-packages?from=2026-11-10&to=2026-11-10')
            ->assertInertia(fn ($page) => $page
                ->where('analytics.summary.total', 5)
                ->where('analytics.summary.available', 2)
                ->where('analytics.summary.scheduled', 1)
                ->where('analytics.summary.expired', 1)
                ->where('analytics.summary.disabled', 1)
                ->where('analytics.trend', [['date' => '2026-11-10', 'packages' => 5]])
                ->where('analytics.range.from', '2026-11-10')
                ->where('analytics.range.to', '2026-11-10')
                ->where('analytics.defaultRange.from', '2026-10-12')
                ->where('analytics.defaultRange.to', '2026-11-10')
                ->where('analytics.timezone', 'UTC')
                ->where('analytics.purchaseMetricsAvailable', false)
                ->where('packages.total', 5)
                ->where('packages.data.4.availabilityStatus', 'available'));

        $this->get('/admin/coin-packages?from=2026-11-10&to=2026-11-10&status=scheduled')
            ->assertInertia(fn ($page) => $page
                ->where('packages.total', 1)
                ->where('packages.data.0.code', 'scheduled')
                ->where('packages.data.0.availabilityStatus', 'scheduled')
                ->where('analytics.summary.total', 5));
        $this->get('/admin/coin-packages?from=2026-11-10&to=2026-11-10&status=available')
            ->assertInertia(fn ($page) => $page
                ->where('packages.total', 2)
                ->where('packages.data.0.availabilityStatus', 'available')
                ->where('packages.data.1.availabilityStatus', 'available'));
    }

    public function test_package_table_sorting_is_allowlisted_stable_and_preserves_query_state(): void
    {
        $this->loginAs('finance-manager');
        foreach ([['low-price', 1000], ['high-price', 9000]] as [$code, $priceMinor]) {
            CoinPackage::query()->create([
                'code' => $code,
                'name' => ucfirst($code),
                'coin_amount' => 100,
                'bonus_coins' => 0,
                'price_minor' => $priceMinor,
                'currency_code' => 'INR',
                'is_active' => true,
                'display_order' => 1,
            ]);
        }

        $this->get('/admin/coin-packages?sort=price_minor&direction=asc&search=price')
            ->assertInertia(fn ($page) => $page
                ->where('filters.sort', 'price_minor')
                ->where('filters.direction', 'asc')
                ->where('packages.data.0.code', 'low-price')
                ->where('packages.data.1.code', 'high-price'));
        $this->get('/admin/coin-packages?sort=price_minor&direction=desc&search=price')
            ->assertInertia(fn ($page) => $page
                ->where('packages.data.0.code', 'high-price')
                ->where('packages.data.1.code', 'low-price'));

        $this->get('/admin/coin-packages?sort=price_minor%20desc')->assertSessionHasErrors('sort');
    }

    public function test_package_filters_validate_date_window_and_availability_state(): void
    {
        $this->loginAs('finance-manager');

        $this->get('/admin/coin-packages?from=2025-01-01&to=2026-11-10')->assertSessionHasErrors('to');
        $this->get('/admin/coin-packages?to=2026-11-10')->assertSessionHasErrors('from');
        $this->get('/admin/coin-packages?from=2026-11-11&to=2026-11-10')->assertSessionHasErrors('to');
        $this->get('/admin/coin-packages?status=unbounded')->assertSessionHasErrors('status');
        $this->get('/admin/coin-packages?sort=name%20desc')->assertSessionHasErrors('sort');
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Finance Admin',
            'email' => $roleSlug.'@finance.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
