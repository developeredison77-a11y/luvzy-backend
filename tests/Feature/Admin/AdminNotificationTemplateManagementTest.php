<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\NotificationTemplate;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class AdminNotificationTemplateManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_super_admin_can_create_and_update_reasoned_in_app_drafts_without_sending(): void
    {
        Queue::fake();
        $admin = $this->loginAs('super-admin');

        $this->post('/admin/notification-templates', [
            'title' => 'Welcome to LUVZY',
            'message' => 'Set up your profile and discover your next conversation.',
            'reason' => 'Create a reviewed welcome message draft for future product integration.',
        ])->assertRedirect()->assertSessionHas('success');

        $template = NotificationTemplate::query()->firstOrFail();
        $this->assertSame('in_app', $template->channel);
        $this->assertSame($admin->id, $template->created_by_admin_id);
        $this->assertSame($admin->id, $template->updated_by_admin_id);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'notification_templates.created',
            'subject_id' => (string) $template->id,
            'reason' => 'Create a reviewed welcome message draft for future product integration.',
        ]);
        $this->assertArrayNotHasKey('message', AdminAuditLog::query()->where('action', 'notification_templates.created')->firstOrFail()->after_values);

        $this->patch('/admin/notification-templates/'.$template->id, [
            'title' => 'Your privacy matters',
            'message' => 'Review your discovery and notification settings at any time.',
            'reason' => 'Update wording to match the approved account settings experience.',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('Your privacy matters', $template->fresh()->title);
        $this->assertSame('Review your discovery and notification settings at any time.', $template->fresh()->message);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'notification_templates.updated',
            'subject_id' => (string) $template->id,
        ]);
        Queue::assertNothingPushed();
    }

    public function test_template_changes_require_reason_and_safe_content_lengths(): void
    {
        $this->loginAs('super-admin');
        $template = NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'Welcome', 'message' => 'A welcome message.']);

        $this->patch('/admin/notification-templates/'.$template->id, [
            'title' => 'Updated welcome',
            'message' => 'A changed welcome message.',
            'reason' => '',
        ])->assertSessionHasErrors('reason');
        $this->assertSame('Welcome', $template->fresh()->title);

        $this->post('/admin/notification-templates', [
            'title' => 'x',
            'message' => str_repeat('x', 1001),
            'reason' => 'Validation boundary check for invalid template content.',
        ])->assertSessionHasErrors(['title', 'message']);
    }

    public function test_template_routes_are_denied_without_template_permission(): void
    {
        $this->loginAs('operations-admin');
        $this->get('/admin/notification-templates')->assertForbidden();
        $this->post('/admin/notification-templates', [
            'title' => 'Unauthorized',
            'message' => 'No template should be created.',
            'reason' => 'Unauthorized attempt to alter notification content.',
        ])->assertForbidden();
        $this->assertDatabaseCount('notification_templates', 0);
    }

    public function test_template_list_searches_paginates_and_rejects_unsafe_sorting(): void
    {
        $this->loginAs('super-admin');
        NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'Welcome member', 'message' => 'Welcome text.']);
        NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'Privacy reminder', 'message' => 'Privacy text.']);
        foreach (range(1, 11) as $number) {
            NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'Template '.$number, 'message' => 'Template text.']);
        }

        $this->get('/admin/notification-templates?search=Privacy&sort=title&direction=asc&per_page=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Notifications/Templates/Index')
                ->where('templates.total', 1)
                ->where('templates.data.0.title', 'Privacy reminder')
                ->where('analytics.draftTemplates', 13)
                ->where('analytics.deliveryAnalyticsAvailable', true)
                ->where('analytics.eligibleRecipients', 0));

        $this->get('/admin/notification-templates?per_page=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('templates.total', 13)
                ->where('templates.per_page', 10)
                ->where('templates.current_page', 1)
                ->has('templates.data', 10)
                ->where('templates.last_page', 2));

        $this->get('/admin/notification-templates?per_page=10&page=2')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('templates.current_page', 2)
                ->has('templates.data', 3));

        $this->get('/admin/notification-templates?sort=message')->assertSessionHasErrors('sort');
        $this->get('/admin/notification-templates?from=2020-01-01&to=2026-11-10')->assertSessionHasErrors('from');
        $this->get('/admin/notification-templates?from=2020-01-01')->assertSessionHasErrors('from');
    }

    public function test_template_permission_adds_only_notification_events_to_scoped_audit_log(): void
    {
        $admin = $this->loginAs('finance-manager');
        $admin->roles()->firstOrFail()->permissions()->attach(AdminPermission::query()->where('slug', 'notifications.templates.manage')->value('id'));
        AdminAuditLog::query()->create(['admin_user_id' => $admin->id, 'action' => 'notification_templates.created', 'result' => 'succeeded']);
        AdminAuditLog::query()->create(['admin_user_id' => $admin->id, 'action' => 'wallets.adjusted', 'result' => 'succeeded']);
        AdminAuditLog::query()->create(['admin_user_id' => $admin->id, 'action' => 'users.status_changed', 'result' => 'succeeded']);

        $this->get('/admin/audit-logs')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('scope', 'finance-and-notifications')
                ->where('logs.total', 2)
                ->where('logs.data', fn ($rows): bool => $rows->pluck('action')->sort()->values()->all() === ['notification_templates.created', 'wallets.adjusted']));
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Admin Test',
            'email' => $roleSlug.'@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'correct-horse-battery-staple',
        ]);

        return $admin;
    }
}
