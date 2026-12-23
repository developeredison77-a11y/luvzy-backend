<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\NotificationCampaign;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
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
        // The test app keeps the login request's guard user (and its permission memo) alive; a real request resolves a fresh one.
        auth('admin')->user()?->forgetPermissionCache();
        AdminAuditLog::query()->create(['admin_user_id' => $admin->id, 'action' => 'notification_templates.created', 'result' => 'succeeded']);
        AdminAuditLog::query()->create(['admin_user_id' => $admin->id, 'action' => 'wallets.adjusted', 'result' => 'succeeded']);
        AdminAuditLog::query()->create(['admin_user_id' => $admin->id, 'action' => 'users.status_changed', 'result' => 'succeeded']);

        $this->get('/admin/audit-logs')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('scope', 'finance-and-notifications-and-accounts analytics-and-spotlight-and-referrals')
                ->where('logs.total', 2)
                ->where('logs.data', fn ($rows): bool => $rows->pluck('action')->sort()->values()->all() === ['notification_templates.created', 'wallets.adjusted']));
    }

    public function test_a_template_keeps_boy_and_girl_content_a_deep_link_an_image_and_its_placeholders(): void
    {
        Storage::fake('public');
        $this->loginAs('super-admin');
        $path = $this->postImage()->assertCreated()->json('data.path');

        $this->post('/admin/notification-templates', [
            'title' => 'Hello {name}', 'message' => 'A message for {name}.',
            'title_boys' => 'Hey {name}', 'message_boys' => 'Boys text for {name}.',
            'title_girls' => 'Hi {name}', 'message_girls' => 'Girls text.',
            'category' => 'system', 'purpose' => 'transactional', 'deep_link' => '/wallet', 'image_path' => $path,
            'reason' => 'Create a personalised template with variants.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $template = NotificationTemplate::query()->firstOrFail();
        $this->assertSame('campaign', $template->kind);
        $this->assertNull($template->key);
        $this->assertSame('system', $template->category);
        $this->assertSame('transactional', $template->purpose);
        $this->assertTrue($template->enabled);
        $this->assertSame('Boys text for {name}.', $template->message_boys);
        $this->assertSame('/wallet', $template->deep_link);
        $this->assertSame($path, $template->image_path);
        $this->assertSame(['name'], $template->placeholders);

        $this->patch('/admin/notification-templates/'.$template->id, [
            'title' => 'Hello', 'message' => 'Plain message.', 'title_boys' => null, 'message_boys' => null,
            'deep_link' => null, 'image_path' => null, 'reason' => 'Remove the variants, link and image.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $template->refresh();
        $this->assertNull($template->message_boys);
        $this->assertNull($template->deep_link);
        $this->assertNull($template->image_path);
        $this->assertSame('Girls text.', $template->message_girls);
    }

    public function test_an_unsafe_deep_link_an_unknown_placeholder_or_a_foreign_image_is_rejected(): void
    {
        Storage::fake('public');
        $this->loginAs('super-admin');
        $base = ['title' => 'Offer', 'message' => 'A reviewed offer.', 'reason' => 'Check the validation of the template content.'];

        foreach (['https://evil.example/x', 'javascript:alert(1)', '/admin/users', '/chats/abc', 'wallet'] as $link) {
            $this->post('/admin/notification-templates', $base + ['deep_link' => $link])->assertSessionHasErrors('deep_link');
        }
        $this->post('/admin/notification-templates', array_merge($base, ['message' => 'Dear {phone}']))->assertSessionHasErrors('message');
        $this->post('/admin/notification-templates', $base + ['image_path' => 'notification-images/missing.png'])->assertSessionHasErrors('image_path');
        $this->post('/admin/notification-templates', $base + ['image_path' => '../../.env'])->assertSessionHasErrors('image_path');
        $this->post('/admin/notification-templates', $base + ['category' => 'nope'])->assertSessionHasErrors('category');
        $this->assertDatabaseCount('notification_templates', 0);

        foreach (['/home', '/chats/12', '/profile/7', '/host-plans'] as $link) {
            $this->post('/admin/notification-templates', $base + ['deep_link' => $link])->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('notification_templates', 4);
    }

    public function test_image_upload_accepts_a_small_jpg_png_or_webp_and_refuses_everything_else(): void
    {
        Storage::fake('public');
        $this->loginAs('super-admin');

        $response = $this->postImage(UploadedFile::fake()->image('banner.png', 600, 300))->assertCreated();
        $path = $response->json('data.path');
        $this->assertMatchesRegularExpression('#^notification-images/[\w-]+\.png$#', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertNotNull($response->json('data.url'));
        $this->postImage(UploadedFile::fake()->image('photo.jpg', 100, 100))->assertCreated();

        $this->postImage(UploadedFile::fake()->image('huge.png', 100, 100)->size(2000))->assertStatus(422)->assertJsonValidationErrors('image');
        $this->postImage(UploadedFile::fake()->image('wide.png', 4000, 100))->assertStatus(422)->assertJsonValidationErrors('image');
        $this->postImage(UploadedFile::fake()->create('vector.svg', 5, 'image/svg+xml'))->assertStatus(422)->assertJsonValidationErrors('image');
        $this->postImage(UploadedFile::fake()->create('script.php', 5, 'text/x-php'))->assertStatus(422)->assertJsonValidationErrors('image');
        $this->postJson('/admin/notification-images', [])->assertStatus(422)->assertJsonValidationErrors('image');
    }

    public function test_image_upload_and_template_writes_need_the_template_permission(): void
    {
        Storage::fake('public');
        $this->loginAs('operations-admin');
        $template = NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'Welcome', 'message' => 'A welcome message.']);

        $this->postImage()->assertForbidden();
        $this->post('/admin/notification-templates/'.$template->id.'/duplicate', ['reason' => 'Unauthorized duplicate attempt.'])->assertForbidden();
        $this->patch('/admin/notification-templates/'.$template->id.'/toggle', ['reason' => 'Unauthorized toggle attempt.'])->assertForbidden();
        $this->delete('/admin/notification-templates/'.$template->id, ['reason' => 'Unauthorized delete attempt.'])->assertForbidden();
        $this->assertNull($template->fresh()->deleted_at);
        $this->assertTrue($template->fresh()->enabled);
    }

    public function test_a_template_can_be_duplicated_toggled_and_soft_deleted_with_an_audit_trail(): void
    {
        $admin = $this->loginAs('super-admin');
        $template = NotificationTemplate::query()->create([
            'channel' => 'in_app', 'title' => 'Weekend offer', 'message' => 'Offer text.', 'title_girls' => 'Girls offer', 'message_girls' => 'Girls text.',
            'category' => 'coins', 'purpose' => 'promotional', 'deep_link' => '/wallet',
        ]);

        $this->post('/admin/notification-templates/'.$template->id.'/duplicate', ['reason' => 'Reuse the weekend offer for next week.'])
            ->assertRedirect()->assertSessionHas('success');
        $copy = NotificationTemplate::query()->where('id', '!=', $template->id)->firstOrFail();
        $this->assertSame('Weekend offer (copy)', $copy->title);
        $this->assertSame('Girls text.', $copy->message_girls);
        $this->assertSame('/wallet', $copy->deep_link);
        $this->assertSame('coins', $copy->category);
        $this->assertFalse($copy->enabled);
        $this->assertNull($copy->key);

        $this->patch('/admin/notification-templates/'.$copy->id.'/toggle', ['reason' => 'Switch the copy on for use in campaigns.'])->assertRedirect();
        $this->assertTrue($copy->fresh()->enabled);
        $this->patch('/admin/notification-templates/'.$copy->id.'/toggle', ['reason' => 'Switch the copy off again.'])->assertRedirect();
        $this->assertFalse($copy->fresh()->enabled);
        $this->patch('/admin/notification-templates/'.$copy->id.'/toggle', [])->assertSessionHasErrors('reason');

        $this->delete('/admin/notification-templates/'.$copy->id, ['reason' => 'The copy is no longer needed.'])->assertRedirect()->assertSessionHas('success');
        $this->assertSoftDeleted('notification_templates', ['id' => $copy->id]);
        $this->patch('/admin/notification-templates/'.$copy->id, ['title' => 'Gone', 'message' => 'Gone text.', 'reason' => 'Editing a deleted template.'])->assertNotFound();

        foreach (['duplicated', 'toggled', 'deleted'] as $action) {
            $this->assertDatabaseHas('admin_audit_logs', ['admin_user_id' => $admin->id, 'action' => 'notification_templates.'.$action]);
        }
    }

    public function test_an_automatic_template_can_be_edited_but_not_deleted_toggled_or_made_a_different_kind(): void
    {
        $this->loginAs('super-admin');
        $this->seed(NotificationTemplateSeeder::class);
        $automatic = NotificationTemplate::query()->where('key', 'missed_call')->firstOrFail();

        $this->delete('/admin/notification-templates/'.$automatic->id, ['reason' => 'Try to delete an automatic template.'])->assertSessionHasErrors('template');
        $this->patch('/admin/notification-templates/'.$automatic->id.'/toggle', ['reason' => 'Try to toggle an automatic template.'])->assertSessionHasErrors('template');
        $this->assertNull($automatic->fresh()->deleted_at);
        $this->assertTrue($automatic->fresh()->enabled);

        $this->patch('/admin/notification-templates/'.$automatic->id, [
            'title' => 'Missed call', 'message' => 'You missed a call from {caller_name}.', 'title_girls' => 'Missed call', 'message_girls' => 'A caller tried to reach you.',
            'purpose' => 'promotional', 'category' => 'custom', 'enabled' => false, 'reason' => 'Reword the missed call notification.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $automatic->refresh();
        $this->assertSame('You missed a call from {caller_name}.', $automatic->message);
        $this->assertSame('A caller tried to reach you.', $automatic->message_girls);
        $this->assertSame('automatic', $automatic->kind);
        $this->assertSame('transactional', $automatic->purpose);
        $this->assertSame('calling', $automatic->category);
        $this->assertTrue($automatic->enabled);
        $this->assertSame('missed_call', $automatic->key);
    }

    public function test_the_index_separates_campaign_templates_from_the_six_automatic_ones_and_reports_stats(): void
    {
        $this->loginAs('super-admin');
        $this->seed(NotificationTemplateSeeder::class);
        $offer = NotificationTemplate::query()->where('key', 'special_discount')->firstOrFail();
        $custom = NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'My custom', 'message' => 'Custom text.']);
        $user = User::factory()->create(['status' => 'active']);
        $campaign = NotificationCampaign::query()->create([
            'template_id' => $offer->id, 'title' => 'Offer', 'message' => 'Offer text.', 'audience_type' => 'all',
            'schedule_type' => 'immediate', 'status' => 'completed', 'admin_reason' => 'Send the discount offer to the test members.',
        ]);
        foreach ([['accepted', now(), null], ['failed', null, null], ['queued', null, now()], ['skipped', null, null]] as [$push, $opened, $clicked]) {
            NotificationDelivery::query()->create([
                'user_id' => $user->id, 'template_key' => 'special_discount', 'campaign_id' => $campaign->id, 'source' => 'campaign',
                'in_app_status' => $push === 'skipped' ? 'skipped' : 'stored', 'push_status' => $push, 'opened_at' => $opened, 'clicked_at' => $clicked,
            ]);
        }
        NotificationDelivery::query()->create(['user_id' => $user->id, 'template_key' => 'missed_call', 'source' => 'automatic', 'in_app_status' => 'stored', 'push_status' => 'accepted']);

        $this->get('/admin/notification-templates?per_page=100')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Notifications/Templates/Index')
            ->where('templates.total', 35)
            ->where('templates.data', fn ($rows): bool => collect($rows)->every(fn ($row): bool => $row['kind'] === 'campaign'))
            ->has('automaticTemplates', 11)
            ->where('automaticTemplates.0.key', 'new_message')
            ->where('campaignTemplates', fn ($rows): bool => collect($rows)->every(fn ($row): bool => $row['kind'] === 'campaign' && $row['enabled']))
            ->has('options.deepLinks')
            ->where('options.image.maxKb', 1024)
            ->where('canManageAutomatic', true)
            ->has('campaigns', 1)
            ->where('campaigns.0.stats', ['recipients' => 4, 'stored' => 3, 'skipped' => 1, 'queued' => 1, 'accepted' => 1, 'failed' => 1, 'pushSkipped' => 0, 'opened' => 1, 'clicked' => 1])
            ->where('templates.data', function ($rows) use ($offer, $custom): bool {
                $byId = collect($rows)->keyBy('id');
                $stats = $byId[$offer->id]['stats'];

                return $stats['accepted'] === 1 && $stats['failed'] === 1 && $stats['queued'] === 1 && $stats['recipients'] === 4
                    && ! array_key_exists('delivered', $stats) && $byId[$custom->id]['stats']['recipients'] === 0;
            }));

        $this->get('/admin/notification-templates?kind=automatic')->assertOk()->assertInertia(fn ($page) => $page
            ->where('templates.total', 11)
            ->where('templates.data', fn ($rows): bool => collect($rows)->every(fn ($row): bool => $row['kind'] === 'automatic' && $row['deletable'] === false)));
        $this->get('/admin/notification-templates?category=coins&purpose=promotional&enabled=1&per_page=100')->assertOk()->assertInertia(fn ($page) => $page
            ->where('templates.data', fn ($rows): bool => count($rows) > 0 && collect($rows)->every(fn ($row): bool => $row['category'] === 'coins' && $row['purpose'] === 'promotional')));
    }

    public function test_only_a_system_template_can_be_transactional(): void
    {
        $this->loginAs('super-admin');
        $base = ['title' => 'Hello', 'message' => 'A message.', 'purpose' => 'transactional', 'reason' => 'Check the transactional rule.'];

        $this->post('/admin/notification-templates', $base + ['category' => 'retention'])->assertSessionHasErrors('purpose');
        $this->post('/admin/notification-templates', $base)->assertSessionHasErrors('purpose');
        $this->post('/admin/notification-templates', $base + ['category' => 'system'])->assertSessionHasNoErrors();
        $this->assertSame(1, NotificationTemplate::query()->count());
    }

    public function test_an_uploaded_image_is_decoded_and_written_again_without_metadata_or_appended_bytes(): void
    {
        Storage::fake('public');
        $this->loginAs('super-admin');
        $file = UploadedFile::fake()->image('promo.jpg', 40, 20);
        file_put_contents($file->getRealPath(), file_get_contents($file->getRealPath()).'<?php echo "polyglot"; ?>');

        $path = $this->postImage($file)->assertCreated()->json('data.path');

        $stored = Storage::disk('public')->get($path);
        $this->assertStringEndsWith('.jpg', $path);
        $this->assertStringNotContainsString('polyglot', $stored);
        $this->assertSame([40, 20], array_slice(getimagesizefromstring($stored), 0, 2));
    }

    public function test_a_file_that_is_not_an_image_is_refused(): void
    {
        Storage::fake('public');
        $this->loginAs('super-admin');
        $file = UploadedFile::fake()->createWithContent('fake.png', 'not an image at all');

        $this->postImage($file)->assertUnprocessable();
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    private function postImage(?UploadedFile $file = null): TestResponse
    {
        return $this->postJson('/admin/notification-images', ['image' => $file ?? UploadedFile::fake()->image('promo.png', 400, 200)]);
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
