<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminAuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_finance_audit_scope_hides_non_finance_events_and_private_log_values(): void
    {
        $actor = $this->loginAs('finance-manager');
        $financeLog = $this->makeLog('wallets.adjustment', 'succeeded', $actor, [
            'reason' => 'Example sensitive reason value.',
            'before_values' => ['balance_units' => 10],
            'after_values' => ['balance_units' => 20],
        ]);
        $this->makeLog('users.suspend', 'succeeded', $actor);

        $this->get('/admin/audit-logs')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Audit/Index')
                ->where('scope', 'finance-and-accounts analytics-and-spotlight-and-referrals')
                ->has('logs.data', 1)
                ->where('logs.data.0.id', $financeLog->id)
                ->missing('logs.data.0.reason')
                ->missing('logs.data.0.before_values')
                ->missing('logs.data.0.after_values'));
    }

    public function test_super_admin_can_filter_all_audit_events(): void
    {
        $actor = $this->loginAs('super-admin');
        $log = $this->makeLog('users.suspend', 'succeeded', $actor);

        $this->get('/admin/audit-logs?result=succeeded&action=users.suspend&actor_id='.$actor->id.'&from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Audit/Index')
                ->where('scope', 'all')
                ->has('logs.data', 1)
                ->where('logs.data.0.id', $log->id));
    }

    public function test_moderator_audit_scope_shows_only_moderation_events(): void
    {
        $actor = $this->loginAs('content-moderator');
        $moderationLog = $this->makeLog('story_reports.evidence_accessed', 'succeeded', $actor);
        $this->makeLog('wallets.adjustment', 'succeeded', $actor);

        $this->get('/admin/audit-logs')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Audit/Index')
                ->where('scope', 'moderation')
                ->has('logs.data', 1)
                ->where('logs.data.0.id', $moderationLog->id)
                ->missing('logs.data.0.reason'));
    }

    public function test_audit_log_requires_permission_and_rejects_unsafe_filters(): void
    {
        $this->loginAs('customer-support');
        $this->get('/admin/audit-logs')->assertForbidden();

        $this->post('/admin/logout');
        $this->loginAs('super-admin');
        $this->get('/admin/audit-logs?sort=action;drop%20table%20users')->assertSessionHasErrors('sort');
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Audit Reviewer',
            'email' => $roleSlug.'@audit.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }

    private function makeLog(string $action, string $result, AdminUser $actor, array $extra = []): AdminAuditLog
    {
        return AdminAuditLog::query()->create(array_merge([
            'admin_user_id' => $actor->id,
            'action' => $action,
            'subject_type' => 'App\\Models\\User',
            'subject_id' => '42',
            'result' => $result,
            'reason' => 'Internal admin reason not exposed on list.',
            'before_values' => ['status' => 'active'],
            'after_values' => ['status' => 'suspended'],
        ], $extra));
    }
}
