<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\NotificationTemplate;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Notifications\NotificationPushPayload;
use App\Services\Notifications\NotificationTemplateCatalog;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class NotificationTemplateSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_forty_five_templates_eleven_automatic_and_thirty_four_campaign(): void
    {
        $this->seed(NotificationTemplateSeeder::class);

        $this->assertSame(45, NotificationTemplate::query()->count());
        $this->assertSame(11, NotificationTemplate::query()->automatic()->count());
        $this->assertSame(34, NotificationTemplate::query()->campaign()->count());
        $this->assertEqualsCanonicalizing(
            AutomaticNotificationKeys::all(),
            NotificationTemplate::query()->automatic()->pluck('key')->all(),
        );
        $this->assertSame(45, NotificationTemplate::query()->distinct()->count('key'));
    }

    public function test_every_seeded_template_is_enabled_valid_and_the_automatic_ones_are_transactional(): void
    {
        $this->seed(NotificationTemplateSeeder::class);

        foreach (NotificationTemplate::query()->get() as $template) {
            $this->assertTrue($template->enabled && $template->boys_enabled && $template->girls_enabled, $template->key);
            $this->assertNotSame('', trim($template->title), $template->key);
            $this->assertLessThanOrEqual(160, mb_strlen($template->title), $template->key);
            $this->assertNotSame('', trim($template->message), $template->key);
            $this->assertSame(1, preg_match(NotificationPushPayload::LINK_PATTERN, (string) $template->deep_link), $template->key.' link');
            $this->assertSame('in_app', $template->channel);
        }
        foreach (NotificationTemplate::query()->automatic()->get() as $template) {
            $this->assertSame($template->key === 'host_online_broadcast' ? 'promotional' : 'transactional', $template->purpose, $template->key);
        }
        $this->assertSame('You have a new message.', NotificationTemplate::query()->where('key', 'new_message')->value('message'));
        $this->assertCount(45, NotificationTemplateCatalog::all());
        foreach (['referral_reward_pending', 'referral_reward_approved', 'referral_reward_rejected'] as $key) {
            $this->assertSame('/referrals', NotificationTemplate::query()->where('key', $key)->value('deep_link'), $key);
            $this->assertSame('coins', NotificationTemplate::query()->where('key', $key)->value('category'), $key);
        }
    }

    public function test_running_twice_changes_nothing_and_keeps_admin_edits(): void
    {
        $this->seed(NotificationTemplateSeeder::class);
        NotificationTemplate::query()->where('key', 'welcome')->firstOrFail()
            ->forceFill(['title' => 'Edited by admin', 'enabled' => false, 'title_girls' => 'Hi host'])->save();

        $this->seed(NotificationTemplateSeeder::class);

        $this->assertSame(45, NotificationTemplate::query()->count());
        $welcome = NotificationTemplate::query()->where('key', 'welcome')->firstOrFail();
        $this->assertSame('Edited by admin', $welcome->title);
        $this->assertFalse($welcome->enabled);
        $this->assertSame('Hi host', $welcome->title_girls);
    }

    public function test_a_soft_deleted_template_is_not_recreated(): void
    {
        $this->seed(NotificationTemplateSeeder::class);
        NotificationTemplate::query()->where('key', 'maintenance')->firstOrFail()->delete();

        $this->seed(NotificationTemplateSeeder::class);

        $this->assertSame(44, NotificationTemplate::query()->count());
        $this->assertSame(45, NotificationTemplate::withTrashed()->count());
    }

    public function test_admin_created_templates_without_a_key_are_untouched(): void
    {
        NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'Draft', 'message' => 'Body']);

        $this->seed(NotificationTemplateSeeder::class);

        $draft = NotificationTemplate::query()->where('title', 'Draft')->firstOrFail();
        $this->assertNull($draft->key);
        $this->assertSame('campaign', $draft->kind);
        $this->assertSame(46, NotificationTemplate::query()->count());
    }

    public function test_notification_migrations_are_reversible_and_remove_only_what_they_added(): void
    {
        $paths = [
            // Newer index over user_notifications.template_key: rolled back first, as migrate:rollback would.
            'database/migrations/2026_12_16_100003_index_user_notifications_by_template_and_time.php',
            'database/migrations/2026_12_12_000004_add_notification_admin_permissions.php',
            'database/migrations/2026_12_12_000003_create_notification_deliveries.php',
            'database/migrations/2026_12_12_000002_create_automatic_notification_tables.php',
            'database/migrations/2026_12_12_000001_extend_notification_templates.php',
        ];
        $migrations = array_map(fn (string $path) => require base_path($path), $paths);

        foreach ($migrations as $migration) {
            $migration->down();
        }
        $this->assertFalse(Schema::hasTable('notification_deliveries'));
        $this->assertFalse(Schema::hasTable('notification_automatic_settings'));
        $this->assertFalse(Schema::hasColumn('notification_templates', 'key'));
        $this->assertFalse(Schema::hasColumn('notification_templates', 'deleted_at'));
        $this->assertFalse(Schema::hasColumn('push_devices', 'notifications_permission'));
        $this->assertFalse(Schema::hasColumn('user_profiles', 'promotional_notifications_enabled'));
        // Columns that existed before these migrations stay.
        $this->assertTrue(Schema::hasColumn('notification_templates', 'title'));
        $this->assertTrue(Schema::hasColumn('user_notifications', 'dedupe_key'));
        $this->assertTrue(Schema::hasColumn('user_profiles', 'notifications_enabled'));
        $this->assertTrue(Schema::hasColumn('notification_campaigns', 'admin_reason'));

        foreach (array_reverse($migrations) as $migration) {
            $migration->up();
        }
        $this->assertTrue(Schema::hasTable('notification_deliveries'));
        $this->assertTrue(Schema::hasColumn('notification_templates', 'key'));

        // Running up() again on a migrated schema is a no-op (every column and table is guarded).
        foreach (array_reverse($migrations) as $migration) {
            $migration->up();
        }
        $this->assertTrue(Schema::hasColumn('notification_campaigns', 'target_user_ids'));
    }
}
