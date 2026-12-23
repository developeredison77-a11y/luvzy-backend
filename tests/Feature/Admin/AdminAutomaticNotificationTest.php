<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Models\UserNotificationOverride;
use App\Services\Notifications\AutomaticNotificationDispatcher;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The Automatic notifications admin page: every switch is changed over HTTP and then a real trigger (the dispatcher
 * the six automatic types go through) is fired, so the test proves the switch changes what the backend does.
 */
final class AdminAutomaticNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'Planned change to the automatic notification settings.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(NotificationTemplateSeeder::class);
    }

    public function test_the_page_shows_master_totals_audiences_the_six_types_and_recent_activity_without_message_text(): void
    {
        $this->loginAs('super-admin');
        $boy = $this->member('boy', 'Arjun Nair');
        $girl = $this->member('girl', 'Meera Das');
        NotificationTemplate::query()->where('key', 'withdrawal_update')->firstOrFail()->forceFill(['enabled' => false])->save();
        NotificationTemplate::query()->where('key', 'missed_call')->firstOrFail()->forceFill(['girls_enabled' => false])->save();
        $this->send('purchase_success', $boy, ['coins' => 500], 'coin-purchase:1:paid');
        $this->send('missed_call', $girl, ['caller_name' => 'Arjun'], 'call:1:missed');

        $this->get('/admin/notifications/automatic')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Notifications/Automatic/Index')
            ->where('master.enabled', true)
            ->where('master.status', 'on')
            ->where('audiences', ['boys' => true, 'girls' => true])
            ->where('summary.total', 11)
            ->where('summary.enabled', 10)
            ->where('summary.disabled', 1)
            ->where('summary.last7Days.recipients', 2)
            ->has('types', 11)
            ->where('types.0.key', 'new_message')
            ->where('types.0.effective', true)
            ->where('types.1.key', 'incoming_call')
            ->where('types.1.boysApplicable', false)
            ->where('types.1.warning', 'Essential call alert. Always sent to girls when a call rings, whatever the master, audience, type and member switches say. It is not a marketing notification.')
            ->where('types.1.essential', true)
            ->where('types.2.key', 'missed_call')
            ->where('types.2.girlsEnabled', false)
            ->where('types.3.key', 'purchase_success')
            ->where('types.3.stats7d.stored', 1)
            ->where('types.4.key', 'withdrawal_update')
            ->where('types.4.enabled', false)
            ->where('types.4.effective', false)
            ->where('types.4.content.title', 'Withdrawal update')
            ->has('recentActivity', 2)
            ->where('recentActivity.0.type', 'missed_call')
            ->where('recentActivity.0.userName', 'Meera Das')
            ->where('recentActivity.0.inApp', 'skipped')
            ->where('recentActivity.0.skipReason', 'audience_off')
            ->where('recentActivity.1.type', 'purchase_success')
            ->where('recentActivity.1.push', 'skipped')
            ->where('canEditContent', true)
            ->where('selectedUser', null));
        $this->assertStringNotContainsString('coins', json_encode(DB::table('notification_deliveries')->get()));
    }

    public function test_the_master_switch_stops_every_trigger_and_turning_it_on_restores_each_type_as_it_was(): void
    {
        $this->loginAs('super-admin');
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera');
        // Warm the policy cache first: a switch must still take effect at once.
        $this->assertSame('stored', $this->send('purchase_success', $boy, [], 'warm:1')->in_app_status);

        $this->patch('/admin/notifications/automatic/types/new_message', ['boys_enabled' => false, 'reason' => self::REASON])->assertRedirect();
        $this->patch('/admin/notifications/automatic/types/withdrawal_update', ['enabled' => false, 'reason' => self::REASON])->assertRedirect();
        $before = $this->typeFlags();

        $this->patch('/admin/notifications/automatic/settings', ['master_enabled' => false, 'reason' => self::REASON])->assertRedirect()->assertSessionHas('success');
        $this->assertFalse(NotificationAutomaticSetting::current()->master_enabled);
        $this->assertSame($before, $this->typeFlags(), 'Turning the master off must not rewrite any per-type flag.');
        foreach (['new_message', 'missed_call', 'purchase_success', 'account_verification'] as $key) {
            $skipped = $this->send($key, $girl, [], "off:$key");
            $this->assertSame('skipped', $skipped->in_app_status, $key);
            $this->assertSame('master_off', $skipped->skip_reason, $key);
        }
        $this->assertSame(1, DB::table('user_notifications')->count(), 'Only the first, warm-up notification exists.');

        $this->patch('/admin/notifications/automatic/settings', ['master_enabled' => true, 'reason' => self::REASON])->assertRedirect();
        $this->assertSame($before, $this->typeFlags(), 'Turning the master on restores the per-type state exactly.');
        $this->assertSame('stored', $this->send('missed_call', $girl, [], 'on:missed')->in_app_status);
        $this->assertSame('type_off', $this->send('withdrawal_update', $girl, [], 'on:withdrawal')->skip_reason);
        $this->assertSame('audience_off', $this->send('new_message', $boy, [], 'on:message')->skip_reason);
        $this->assertSame('stored', $this->send('new_message', $girl, [], 'on:message:girl')->in_app_status);
    }

    public function test_an_unseeded_type_shows_as_effective_with_a_flag_and_can_be_switched_off_which_seeds_its_row(): void
    {
        $this->loginAs('super-admin');
        NotificationTemplate::withTrashed()->where('key', 'missed_call')->forceDelete();

        $this->get('/admin/notifications/automatic')->assertOk()->assertInertia(fn ($page) => $page
            ->where('types.2.key', 'missed_call')
            ->where('types.2.seeded', false)
            ->where('types.2.enabled', true)
            ->where('types.2.effective', true)
            ->where('types.2.girlsEnabled', true)
            ->where('summary.enabled', 11));

        $this->patch('/admin/notifications/automatic/types/missed_call', ['enabled' => false, 'reason' => self::REASON])->assertRedirect()->assertSessionHasNoErrors();

        $row = NotificationTemplate::query()->where('key', 'missed_call')->sole();
        $this->assertFalse($row->enabled);
        $this->assertTrue($row->girls_enabled);
        $this->assertSame('Missed call', $row->title);
        $this->get('/admin/notifications/automatic')->assertInertia(fn ($page) => $page->where('types.2.seeded', true)->where('types.2.effective', false));
    }

    public function test_the_incoming_call_is_shown_as_essential_and_still_effective_with_the_master_off(): void
    {
        $this->loginAs('super-admin');
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();

        $this->get('/admin/notifications/automatic')->assertInertia(fn ($page) => $page
            ->where('types.1.key', 'incoming_call')
            ->where('types.1.essential', true)
            ->where('types.1.effective', true)
            ->where('types.1.warning', 'Essential call alert. Always sent to girls when a call rings, whatever the master, audience, type and member switches say. It is not a marketing notification.')
            ->where('types.2.essential', false));
    }

    public function test_an_essential_type_and_its_member_override_cannot_be_changed(): void
    {
        $this->loginAs('super-admin');
        $girl = $this->member('girl', 'Meera');
        $before = NotificationTemplate::query()->where('key', 'incoming_call')->first()?->only(['enabled', 'boys_enabled', 'girls_enabled']);
        $audits = DB::table('admin_audit_logs')->count();

        $this->patch('/admin/notifications/automatic/types/incoming_call', ['enabled' => false, 'girls_enabled' => false, 'reason' => self::REASON])->assertStatus(422);
        $this->putJson('/admin/notifications/automatic/users/'.$girl->id.'/overrides', ['template_key' => 'incoming_call', 'enabled' => false, 'reason' => self::REASON])->assertStatus(422)
            ->assertJsonPath('message', 'Essential call alert. Always sent to girls when a call rings, whatever the master, audience, type and member switches say. It is not a marketing notification.');

        $this->assertSame($before, NotificationTemplate::query()->where('key', 'incoming_call')->first()?->only(['enabled', 'boys_enabled', 'girls_enabled']));
        $this->assertSame(0, UserNotificationOverride::query()->where('user_id', $girl->id)->count());
        $this->assertSame($audits, DB::table('admin_audit_logs')->count());
    }

    public function test_a_type_switch_changes_only_that_type_and_both_directions_take_effect_at_once(): void
    {
        $this->loginAs('super-admin');
        $girl = $this->member('girl', 'Meera');
        $this->assertSame('stored', $this->send('missed_call', $girl, [], 'a:1')->in_app_status);

        $this->patch('/admin/notifications/automatic/types/missed_call', ['enabled' => false, 'reason' => self::REASON])->assertRedirect();
        $this->assertSame('type_off', $this->send('missed_call', $girl, [], 'a:2')->skip_reason);
        $this->assertSame('stored', $this->send('purchase_success', $girl, [], 'a:3')->in_app_status);

        $this->patch('/admin/notifications/automatic/types/missed_call', ['enabled' => true, 'reason' => self::REASON])->assertRedirect();
        $this->assertSame('stored', $this->send('missed_call', $girl, [], 'a:4')->in_app_status);
    }

    public function test_boys_and_girls_can_be_switched_per_type_and_globally(): void
    {
        $this->loginAs('super-admin');
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera');

        $this->patch('/admin/notifications/automatic/types/purchase_success', ['girls_enabled' => false, 'reason' => self::REASON])->assertRedirect();
        $this->assertSame('stored', $this->send('purchase_success', $boy, [], 'b:1')->in_app_status);
        $this->assertSame('audience_off', $this->send('purchase_success', $girl, [], 'b:2')->skip_reason);
        $this->assertSame('stored', $this->send('new_message', $girl, [], 'b:3')->in_app_status);

        $this->patch('/admin/notifications/automatic/settings', ['boys_enabled' => false, 'reason' => self::REASON])->assertRedirect();
        $this->assertSame('audience_off', $this->send('new_message', $boy, [], 'b:4')->skip_reason);
        $this->assertSame('stored', $this->send('new_message', $girl, [], 'b:5')->in_app_status);
        $this->assertTrue(NotificationAutomaticSetting::current()->master_enabled);
        $this->assertTrue(NotificationAutomaticSetting::current()->girls_enabled);

        $this->patch('/admin/notifications/automatic/settings', ['boys_enabled' => true, 'girls_enabled' => false, 'reason' => self::REASON])->assertRedirect();
        $this->assertSame('stored', $this->send('account_verification', $boy, [], 'b:6')->in_app_status);
        $this->assertSame('audience_off', $this->send('account_verification', $girl, [], 'b:7')->skip_reason);
    }

    public function test_a_member_override_disables_one_type_for_one_member_and_reset_restores_the_defaults(): void
    {
        $this->loginAs('super-admin');
        $boy = $this->member('boy', 'Arjun');
        $other = $this->member('boy', 'Kabir');
        $this->assertSame('stored', $this->send('purchase_success', $boy, [], 'c:warm')->in_app_status);

        $this->putJson("/admin/notifications/automatic/users/{$boy->id}/overrides", ['template_key' => 'purchase_success', 'enabled' => false, 'reason' => self::REASON])
            ->assertOk()
            ->assertJsonPath('data.overrideCount', 1)
            ->assertJsonPath('data.types.3.key', 'purchase_success')
            ->assertJsonPath('data.types.3.allowed', false)
            ->assertJsonPath('data.types.3.reason', 'user_override')
            ->assertJsonPath('data.types.3.override', false);
        $this->assertSame('user_override', $this->send('purchase_success', $boy, [], 'c:1')->skip_reason);
        $this->assertSame('stored', $this->send('purchase_success', $other, [], 'c:2')->in_app_status);
        $this->assertSame('stored', $this->send('new_message', $boy, [], 'c:3')->in_app_status, 'Only that type is overridden.');

        // An "on" override lifts a boys-off setting for that member, but only that member.
        $this->patch('/admin/notifications/automatic/types/new_message', ['boys_enabled' => false, 'reason' => self::REASON])->assertRedirect();
        $this->assertSame('audience_off', $this->send('new_message', $other, [], 'c:4')->skip_reason);
        $this->putJson("/admin/notifications/automatic/users/{$boy->id}/overrides", ['template_key' => 'new_message', 'enabled' => true, 'reason' => self::REASON])->assertOk();
        $this->assertSame('stored', $this->send('new_message', $boy, [], 'c:5')->in_app_status);

        // Removing one override with null makes that type inherited again.
        $this->putJson("/admin/notifications/automatic/users/{$boy->id}/overrides", ['template_key' => 'purchase_success', 'enabled' => null, 'reason' => self::REASON])
            ->assertOk()->assertJsonPath('data.overrideCount', 1)->assertJsonPath('data.types.3.override', null);
        $this->assertSame('stored', $this->send('purchase_success', $boy, [], 'c:6')->in_app_status);

        $this->deleteJson("/admin/notifications/automatic/users/{$boy->id}/overrides", ['reason' => self::REASON])
            ->assertOk()->assertJsonPath('data.overrideCount', 0);
        $this->assertSame(0, UserNotificationOverride::query()->where('user_id', $boy->id)->count());
        $this->assertSame('audience_off', $this->send('new_message', $boy, [], 'c:7')->skip_reason);
    }

    public function test_the_master_switch_and_a_disabled_type_win_over_a_member_override(): void
    {
        $this->loginAs('super-admin');
        $girl = $this->member('girl', 'Meera');
        $this->putJson("/admin/notifications/automatic/users/{$girl->id}/overrides", ['template_key' => 'missed_call', 'enabled' => true, 'reason' => self::REASON])->assertOk();
        $this->assertSame('stored', $this->send('missed_call', $girl, [], 'd:1')->in_app_status);

        $this->patch('/admin/notifications/automatic/types/missed_call', ['enabled' => false, 'reason' => self::REASON])->assertRedirect();
        $this->assertSame('type_off', $this->send('missed_call', $girl, [], 'd:2')->skip_reason);
        $this->patch('/admin/notifications/automatic/types/missed_call', ['enabled' => true, 'reason' => self::REASON])->assertRedirect();

        $this->patch('/admin/notifications/automatic/settings', ['master_enabled' => false, 'reason' => self::REASON])->assertRedirect();
        $this->assertSame('master_off', $this->send('missed_call', $girl, [], 'd:3')->skip_reason);
        $this->getJson("/admin/notifications/automatic/users/{$girl->id}")->assertOk()
            ->assertJsonPath('data.types.2.allowed', false)->assertJsonPath('data.types.2.reason', 'master_off')->assertJsonPath('data.types.2.override', true);
    }

    public function test_the_member_lookup_finds_members_and_shows_the_effective_setting_of_each_type(): void
    {
        $this->loginAs('super-admin');
        $girl = $this->member('girl', 'Meera Das', ['email' => 'meera.secret@example.test']);
        $this->member('boy', 'Meeran Boy');
        DB::table('user_profiles')->where('user_id', $girl->id)->update(['notifications_enabled' => false]);

        $this->getJson('/admin/notifications/automatic/users?search=Meera')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Meera Das')->assertJsonPath('data.0.profile_type', 'girl')->assertJsonPath('data.0.notifications_enabled', false);
        $this->getJson('/admin/notifications/automatic/users?search='.$girl->id)->assertOk()->assertJsonPath('data.0.id', $girl->id);
        $this->getJson('/admin/notifications/automatic/users?search=%25%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/admin/notifications/automatic/users')->assertStatus(422);

        $this->getJson("/admin/notifications/automatic/users/{$girl->id}")->assertOk()
            ->assertJsonPath('data.id', $girl->id)
            ->assertJsonPath('data.profileType', 'girl')
            ->assertJsonPath('data.notificationsEnabled', false)
            ->assertJsonCount(11, 'data.types')
            ->assertJsonPath('data.types.0.key', 'new_message')
            ->assertJsonPath('data.types.0.allowed', false)
            ->assertJsonPath('data.types.0.reason', 'user_opted_out');
        $this->get('/admin/notifications/automatic?user='.$girl->id)->assertInertia(fn ($page) => $page->where('selectedUser.id', $girl->id)->has('selectedUser.types', 11));
        $this->getJson('/admin/notifications/automatic/users/999999')->assertNotFound();
    }

    public function test_every_write_needs_a_reason_and_a_valid_body(): void
    {
        $this->loginAs('super-admin');
        $girl = $this->member('girl', 'Meera');
        $before = NotificationAutomaticSetting::current()->only(['master_enabled', 'boys_enabled', 'girls_enabled']);

        $this->patch('/admin/notifications/automatic/settings', ['master_enabled' => false])->assertSessionHasErrors('reason');
        $this->patch('/admin/notifications/automatic/settings', ['master_enabled' => false, 'reason' => 'too short'])->assertSessionHasErrors('reason');
        $this->patch('/admin/notifications/automatic/settings', ['reason' => self::REASON])->assertSessionHasErrors(['master_enabled', 'boys_enabled', 'girls_enabled']);
        $this->patch('/admin/notifications/automatic/settings', ['master_enabled' => 'maybe', 'reason' => self::REASON])->assertSessionHasErrors('master_enabled');
        $this->patch('/admin/notifications/automatic/types/missed_call', ['reason' => self::REASON])->assertSessionHasErrors('enabled');
        $this->patch('/admin/notifications/automatic/types/missed_call', ['enabled' => false, 'reason' => str_repeat('x', 1001)])->assertSessionHasErrors('reason');
        $this->patch('/admin/notifications/automatic/types/not_a_type', ['enabled' => false, 'reason' => self::REASON])->assertNotFound();
        $this->patch('/admin/notifications/automatic/types/welcome', ['enabled' => false, 'reason' => self::REASON])->assertNotFound();
        $this->putJson("/admin/notifications/automatic/users/{$girl->id}/overrides", ['template_key' => 'welcome', 'enabled' => false, 'reason' => self::REASON])->assertStatus(422)->assertJsonValidationErrors('template_key');
        $this->putJson("/admin/notifications/automatic/users/{$girl->id}/overrides", ['template_key' => 'missed_call', 'reason' => self::REASON])->assertStatus(422)->assertJsonValidationErrors('enabled');
        $this->putJson("/admin/notifications/automatic/users/{$girl->id}/overrides", ['template_key' => 'missed_call', 'enabled' => false])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->deleteJson("/admin/notifications/automatic/users/{$girl->id}/overrides", [])->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->assertSame($before, NotificationAutomaticSetting::current()->only(['master_enabled', 'boys_enabled', 'girls_enabled']));
        $this->assertTrue(NotificationTemplate::query()->where('key', 'missed_call')->firstOrFail()->enabled);
        $this->assertSame(0, UserNotificationOverride::query()->count());
    }

    public function test_every_write_is_audited_with_the_before_and_after_values(): void
    {
        $admin = $this->loginAs('super-admin');
        $girl = $this->member('girl', 'Meera');

        $this->patch('/admin/notifications/automatic/settings', ['master_enabled' => false, 'reason' => 'Pause everything for the maintenance window.'])->assertRedirect();
        $this->patch('/admin/notifications/automatic/types/missed_call', ['girls_enabled' => false, 'reason' => 'Girls get calls in app only for now.'])->assertRedirect();
        $this->putJson("/admin/notifications/automatic/users/{$girl->id}/overrides", ['template_key' => 'missed_call', 'enabled' => true, 'reason' => 'Support asked to keep her alerts on.'])->assertOk();
        $this->deleteJson("/admin/notifications/automatic/users/{$girl->id}/overrides", ['reason' => 'Support case closed, back to defaults.'])->assertOk();

        $logs = DB::table('admin_audit_logs')->where('admin_user_id', $admin->id)->where('action', 'like', 'notifications.automatic_%')->orderBy('id')->get();
        $this->assertSame(
            ['notifications.automatic_settings_updated', 'notifications.automatic_type_updated', 'notifications.automatic_override_set', 'notifications.automatic_overrides_reset'],
            $logs->pluck('action')->all(),
        );
        $this->assertSame(['master_enabled' => true], json_decode((string) $logs[0]->before_values, true));
        $this->assertSame(['master_enabled' => false], json_decode((string) $logs[0]->after_values, true));
        $this->assertSame('Pause everything for the maintenance window.', $logs[0]->reason);
        $this->assertSame(['girls_enabled' => true, 'template_key' => 'missed_call'], json_decode((string) $logs[1]->before_values, true));
        $this->assertSame(['girls_enabled' => false, 'template_key' => 'missed_call'], json_decode((string) $logs[1]->after_values, true));
        $this->assertSame((string) $girl->id, $logs[2]->subject_id);
        $this->assertSame(['overrides' => ['missed_call' => true]], json_decode((string) $logs[3]->before_values, true));
    }

    public function test_the_automatic_routes_are_denied_without_the_automatic_permission(): void
    {
        $this->loginAs('operations-admin');
        $girl = $this->member('girl', 'Meera');

        $this->get('/admin/notifications/automatic')->assertForbidden();
        $this->patch('/admin/notifications/automatic/settings', ['master_enabled' => false, 'reason' => self::REASON])->assertForbidden();
        $this->patch('/admin/notifications/automatic/types/missed_call', ['enabled' => false, 'reason' => self::REASON])->assertForbidden();
        $this->getJson('/admin/notifications/automatic/users?search=Meera')->assertForbidden();
        $this->getJson("/admin/notifications/automatic/users/{$girl->id}")->assertForbidden();
        $this->putJson("/admin/notifications/automatic/users/{$girl->id}/overrides", ['template_key' => 'missed_call', 'enabled' => false, 'reason' => self::REASON])->assertForbidden();
        $this->deleteJson("/admin/notifications/automatic/users/{$girl->id}/overrides", ['reason' => self::REASON])->assertForbidden();
        $this->assertTrue(NotificationAutomaticSetting::current()->master_enabled);
        $this->assertSame(0, UserNotificationOverride::query()->count());
    }

    /** @return array<string, array{enabled: bool, boys: bool, girls: bool}> */
    private function typeFlags(): array
    {
        return NotificationTemplate::query()->automatic()->orderBy('key')->get()
            ->mapWithKeys(fn (NotificationTemplate $template): array => [(string) $template->key => ['enabled' => $template->enabled, 'boys' => $template->boys_enabled, 'girls' => $template->girls_enabled]])
            ->all();
    }

    /** @param  array<string, scalar|null>  $vars */
    private function send(string $key, User $user, array $vars, string $dedupe): NotificationDelivery
    {
        $delivery = app(AutomaticNotificationDispatcher::class)->send($key, $user, $vars, [], $dedupe);
        $this->assertNotNull($delivery, "$key produced no delivery row");

        return $delivery;
    }

    /** @param  array<string, mixed>  $attributes */
    private function member(string $type, string $name, array $attributes = []): User
    {
        $user = User::factory()->create(['name' => $name, 'status' => 'active'] + $attributes);
        $user->profile()->create(['account_type' => $type])->forceFill(['notifications_enabled' => true])->save();

        return $user;
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Automatic Admin',
            'email' => $roleSlug.'@automatic.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
