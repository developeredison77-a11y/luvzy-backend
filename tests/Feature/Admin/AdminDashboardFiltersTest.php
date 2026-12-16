<?php

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminDashboardFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $admin = AdminUser::query()->create([
            'name' => 'Dashboard Preview Admin',
            'email' => 'dashboard-preview@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'correct-horse-battery-staple',
        ])->assertRedirect('/admin/dashboard');
    }

    public function test_dashboard_defaults_to_a_rolling_thirty_day_range_with_stored_record_analytics(): void
    {
        $today = Carbon::now(config('app.timezone'))->toDateString();
        $start = Carbon::parse($today, config('app.timezone'))->subDays(29)->toDateString();

        $this->get('/admin/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.from', $start)
                ->where('filters.to', $today)
                ->where('filters.minDate', Carbon::parse($today, config('app.timezone'))->subDays(365)->toDateString())
                ->where('filters.maxDate', $today)
                ->where('range.from', $start)
                ->where('range.to', $today)
                // Stored-record analytics (decision 2026-11-14) replaced the static demo payload, so these props exist.
                ->has('summary.totalUsers')
                ->has('registrations')
                ->has('metrics')
                ->missing('recentUsers')
                ->missing('recentLedgerEntries')
                ->missing('recentWithdrawals')
                ->missing('persisted')
                ->missing('moduleMetrics'));
    }

    public function test_custom_start_and_end_dates_are_preserved_for_sample_analytics(): void
    {
        $from = Carbon::now(config('app.timezone'))->subDays(12)->toDateString();
        $to = Carbon::now(config('app.timezone'))->subDays(3)->toDateString();

        $this->get('/admin/dashboard?from='.$from.'&to='.$to)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.from', $from)
                ->where('filters.to', $to)
                ->where('range.from', $from)
                ->where('range.to', $to));
    }

    public function test_only_start_and_end_dates_affect_the_dashboard_range(): void
    {
        $today = Carbon::now(config('app.timezone'))->toDateString();
        $start = Carbon::parse($today, config('app.timezone'))->subDays(29)->toDateString();

        $this->get('/admin/dashboard?period=this_year&breakdown=hourly&metric=profit&payment_status=failed')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.from', $start)
                ->where('filters.to', $today));
    }

    public function test_invalid_and_partial_date_ranges_are_rejected(): void
    {
        $today = Carbon::now(config('app.timezone'))->toDateString();
        $yesterday = Carbon::parse($today, config('app.timezone'))->subDay()->toDateString();

        $this->get('/admin/dashboard?from='.$today)->assertSessionHasErrors('from');
        $this->get('/admin/dashboard?to='.$today)->assertSessionHasErrors('from');
        $this->get('/admin/dashboard?from='.$today.'&to='.$yesterday)->assertSessionHasErrors('to');
        $this->get('/admin/dashboard?from=2026-11-01%20OR%201=1&to='.$today)->assertSessionHasErrors('from');
        $this->get('/admin/dashboard?from='.$today.'&to='.Carbon::parse($today, config('app.timezone'))->addDay()->toDateString())->assertSessionHasErrors('to');
    }

    public function test_date_range_cannot_exceed_three_hundred_sixty_six_days(): void
    {
        $today = Carbon::now(config('app.timezone'))->toDateString();
        $this->get('/admin/dashboard?from='.Carbon::parse($today, config('app.timezone'))->subDays(366)->toDateString().'&to='.$today)
            ->assertSessionHasErrors('from');

        $this->get('/admin/dashboard?from='.Carbon::parse($today, config('app.timezone'))->subDays(365)->toDateString().'&to='.$today)
            ->assertOk();
    }
}
