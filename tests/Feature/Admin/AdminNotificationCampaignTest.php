<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Jobs\DeliverNotificationCampaign;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\NotificationCampaign;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class AdminNotificationCampaignTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_authorized_admin_can_queue_an_immediate_campaign_for_active_opted_in_users(): void
    {
        Queue::fake();
        $admin = $this->loginAs('super-admin');
        $user = User::factory()->create(['status' => 'active']);
        $user->profile()->create(['account_type' => 'girl', 'notifications_enabled' => true]);
        $template = NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'A service update', 'message' => 'A reviewed customer update.']);

        $this->post('/admin/notification-campaigns', [
            'template_id' => $template->id,
            'audience_type' => 'all',
            'schedule_type' => 'immediate',
            'reason' => 'Send an approved service update to opted-in active customers.',
        ])->assertRedirect()->assertSessionHas('success');

        $campaign = NotificationCampaign::query()->firstOrFail();
        $this->assertSame('queued', $campaign->status);
        $this->assertSame($template->title, $campaign->title);
        $this->assertSame(1, $campaign->runs()->count());
        Queue::assertPushed(DeliverNotificationCampaign::class);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'notification.campaign_created',
            'subject_id' => (string) $campaign->id,
        ]);
    }

    public function test_admin_search_only_returns_opted_in_active_notification_recipients(): void
    {
        $this->loginAs('super-admin');
        $eligible = User::factory()->create(['name' => 'Eligible Member', 'status' => 'active']);
        $eligible->profile()->create(['account_type' => 'boy', 'notifications_enabled' => true]);
        $optedOut = User::factory()->create(['name' => 'Eligible Opted Out', 'status' => 'active']);
        $optedOut->profile()->create(['account_type' => 'boy', 'notifications_enabled' => false]);

        $this->getJson('/admin/notification-campaigns/recipients?search=Eligible')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $eligible->id);
    }

    public function test_admin_can_cancel_a_daily_campaign_after_prior_runs_completed(): void
    {
        $this->loginAs('super-admin');
        $campaign = NotificationCampaign::query()->create([
            'title' => 'Daily service update',
            'message' => 'A daily update for opted-in members.',
            'audience_type' => 'all',
            'schedule_type' => 'daily',
            'starts_on' => now('UTC')->subDay()->toDateString(),
            'daily_send_time' => '09:00',
            'next_run_at' => now('UTC')->addDay(),
            'status' => 'scheduled',
            'admin_reason' => 'Stop future recurring service notification messages.',
        ]);
        $campaign->runs()->create([
            'scheduled_for' => now('UTC')->subDay(),
            'status' => 'completed',
            'completed_at' => now('UTC')->subDay(),
            'recipient_count' => 3,
        ]);

        $this->patch("/admin/notification-campaigns/{$campaign->id}/cancel", [
            'reason' => 'Stop future recurring service notification messages.',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('cancelled', $campaign->fresh()->status);
        $this->assertNull($campaign->fresh()->next_run_at);
    }

    public function test_admin_can_schedule_once_daily_and_date_range_campaigns(): void
    {
        Queue::fake();
        $this->loginAs('super-admin');
        $user = User::factory()->create(['status' => 'active']);
        $user->profile()->create(['account_type' => 'girl', 'notifications_enabled' => true]);
        $template = NotificationTemplate::query()->create([
            'channel' => 'in_app', 'title' => 'Scheduled update', 'message' => 'A scheduled service update.',
        ]);
        $tomorrow = now('UTC')->addDay()->toDateString();
        $schedules = [
            ['schedule_type' => 'once', 'scheduled_at' => $tomorrow.'T10:30'],
            ['schedule_type' => 'daily', 'starts_on' => $tomorrow, 'daily_send_time' => '09:15'],
            ['schedule_type' => 'daily_range', 'starts_on' => $tomorrow, 'ends_on' => now('UTC')->addDays(3)->toDateString(), 'daily_send_time' => '09:15'],
        ];

        foreach ($schedules as $schedule) {
            $this->post('/admin/notification-campaigns', array_merge([
                'template_id' => $template->id,
                'audience_type' => 'all',
                'reason' => 'Send the reviewed update on its selected schedule.',
            ], $schedule))->assertRedirect()->assertSessionHas('success');
        }

        $campaigns = NotificationCampaign::query()->orderBy('id')->get();
        $this->assertSame(['once', 'daily', 'daily_range'], $campaigns->pluck('schedule_type')->all());
        $this->assertSame(['scheduled', 'scheduled', 'scheduled'], $campaigns->pluck('status')->all());
        $this->assertTrue($campaigns->every(fn (NotificationCampaign $campaign): bool => $campaign->next_run_at !== null));
        // A scheduled campaign is never delivered at once. (Creating the fixture member queues the admin realtime
        // broadcast AdminUsersUpdated, which is not a delivery.)
        Queue::assertNotPushed(DeliverNotificationCampaign::class);
    }

    public function test_a_campaign_stores_the_audience_filters_content_overrides_and_delivery_limits(): void
    {
        Queue::fake();
        Storage::fake('public');
        Storage::disk('public')->put('notification-images/banner.png', 'png');
        $this->loginAs('super-admin');
        $boy = $this->member('boy', ['is_verified' => true]);
        $girl = $this->member('girl', ['is_verified' => true, 'last_seen_at' => now()]);
        $template = NotificationTemplate::query()->create([
            'channel' => 'in_app', 'title' => 'Weekend offer', 'message' => 'Offer text.', 'title_girls' => 'Girls offer', 'deep_link' => '/wallet', 'purpose' => 'promotional', 'category' => 'system',
        ]);

        $this->post('/admin/notification-campaigns', [
            'template_id' => $template->id, 'audience_type' => 'girls', 'audience_filters' => ['verification' => 'verified', 'activity' => 'active'],
            'schedule_type' => 'immediate', 'message' => 'A tuned message for {name}.', 'image_path' => 'notification-images/banner.png', 'deep_link' => '/home',
            'purpose' => 'transactional', 'expires_at' => now()->addDays(3)->toDateTimeString(), 'quiet_hours_start' => '22:00', 'quiet_hours_end' => '08:00',
            'frequency_cap_per_day' => 2, 'dedupe_hours' => 24, 'reason' => 'Send the tuned weekend offer to verified active girls.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $campaign = NotificationCampaign::query()->firstOrFail();
        $this->assertSame('profile_type', $campaign->audience_type);
        $this->assertSame('girl', $campaign->profile_type);
        $this->assertSame(['verification' => 'verified', 'activity' => 'active'], $campaign->audience_filters);
        $this->assertSame('Weekend offer', $campaign->title);
        $this->assertSame('A tuned message for {name}.', $campaign->message);
        $this->assertSame('Girls offer', $campaign->title_girls);
        $this->assertSame('/home', $campaign->deep_link);
        $this->assertSame('notification-images/banner.png', $campaign->image_path);
        $this->assertSame('transactional', $campaign->purpose);
        $this->assertSame('22:00', substr((string) $campaign->quiet_hours_start, 0, 5));
        $this->assertSame(2, $campaign->frequency_cap_per_day);
        $this->assertSame(24, $campaign->dedupe_hours);
        $this->assertNotNull($campaign->expires_at);
        Queue::assertPushed(DeliverNotificationCampaign::class, fn ($job): bool => $job->queue === 'push-bulk');
        $this->assertDatabaseMissing('notification_campaigns', ['target_user_id' => $boy->id]);
        $this->assertNotNull($girl);
    }

    public function test_an_individual_campaign_names_up_to_fifty_active_members_and_a_bad_recipient_is_refused(): void
    {
        Queue::fake();
        $this->loginAs('super-admin');
        $template = $this->template();
        $first = $this->member('boy');
        $second = $this->member('girl');
        $suspended = $this->member('boy', ['status' => 'suspended']);
        $base = ['template_id' => $template->id, 'audience_type' => 'individual', 'schedule_type' => 'immediate', 'reason' => 'Send a note to a few named members.'];

        $this->post('/admin/notification-campaigns', $base + ['target_user_ids' => [$first->id, $second->id]])->assertRedirect()->assertSessionHasNoErrors();
        $campaign = NotificationCampaign::query()->firstOrFail();
        $this->assertSame([$first->id, $second->id], $campaign->target_user_ids);
        $this->assertSame($first->id, $campaign->target_user_id);

        $this->post('/admin/notification-campaigns', $base + ['target_user_ids' => []])->assertSessionHasErrors('target_user_ids');
        $this->post('/admin/notification-campaigns', $base + ['target_user_ids' => [$first->id, 999999]])->assertSessionHasErrors('target_user_ids.1');
        $this->post('/admin/notification-campaigns', $base + ['target_user_ids' => [$first->id, $suspended->id]])->assertSessionHasErrors('target_user_ids');
        $this->post('/admin/notification-campaigns', $base + ['target_user_ids' => range(1, 51)])->assertSessionHasErrors('target_user_ids');
        $this->assertSame(1, NotificationCampaign::query()->count());
    }

    public function test_invalid_content_templates_and_delivery_limits_return_validation_errors(): void
    {
        Queue::fake();
        Storage::fake('public');
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->loginAs('super-admin');
        $this->member('boy');
        $template = $this->template();
        $disabled = NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'Off', 'message' => 'Off text.', 'enabled' => false]);
        $automatic = NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'Auto', 'message' => 'Auto text.', 'kind' => 'automatic', 'key' => 'missed_call']);
        $deleted = NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'Deleted', 'message' => 'Deleted text.']);
        $deleted->delete();
        $base = ['template_id' => $template->id, 'audience_type' => 'all', 'schedule_type' => 'immediate', 'reason' => 'Validate the campaign request rules.'];

        $this->post('/admin/notification-campaigns', ['template_id' => $disabled->id] + $base)->assertSessionHasErrors('template_id');
        $this->post('/admin/notification-campaigns', ['template_id' => $automatic->id] + $base)->assertSessionHasErrors('template_id');
        $this->post('/admin/notification-campaigns', ['template_id' => $deleted->id] + $base)->assertSessionHasErrors('template_id');
        $this->post('/admin/notification-campaigns', $base + ['deep_link' => 'https://evil.example'])->assertSessionHasErrors('deep_link');
        $this->post('/admin/notification-campaigns', $base + ['image_path' => 'notification-images/none.png'])->assertSessionHasErrors('image_path');
        $this->post('/admin/notification-campaigns', $base + ['message' => 'Dear {phone}'])->assertSessionHasErrors('message');
        $this->post('/admin/notification-campaigns', ['audience_type' => 'everyone'] + $base)->assertSessionHasErrors('audience_type');
        $this->post('/admin/notification-campaigns', $base + ['audience_filters' => ['activity' => 'sometimes']])->assertSessionHasErrors('audience_filters.activity');
        $this->post('/admin/notification-campaigns', $base + ['quiet_hours_start' => '22:00'])->assertSessionHasErrors('quiet_hours_end');
        $this->post('/admin/notification-campaigns', $base + ['quiet_hours_start' => '25:00', 'quiet_hours_end' => '08:00'])->assertSessionHasErrors('quiet_hours_start');
        $this->post('/admin/notification-campaigns', $base + ['frequency_cap_per_day' => 0])->assertSessionHasErrors('frequency_cap_per_day');
        $this->post('/admin/notification-campaigns', $base + ['dedupe_hours' => 5000])->assertSessionHasErrors('dedupe_hours');
        $this->post('/admin/notification-campaigns', $base + ['expires_at' => now()->subDay()->toDateTimeString()])->assertSessionHasErrors('expires_at');
        $this->post('/admin/notification-campaigns', ['schedule_type' => 'once', 'scheduled_at' => now()->addDays(2)->toDateTimeString(), 'expires_at' => now()->addDay()->toDateTimeString()] + $base)->assertSessionHasErrors('expires_at');
        $this->post('/admin/notification-campaigns', array_merge($base, ['reason' => '']))->assertSessionHasErrors('reason');

        $this->assertSame(0, NotificationCampaign::query()->count());
        Queue::assertNotPushed(DeliverNotificationCampaign::class);
    }

    public function test_a_transactional_campaign_needs_a_system_template(): void
    {
        Queue::fake();
        $this->loginAs('super-admin');
        $this->member('boy');
        $template = $this->template();
        $base = ['template_id' => $template->id, 'audience_type' => 'all', 'schedule_type' => 'immediate', 'reason' => 'Check the transactional rule.'];

        $this->post('/admin/notification-campaigns', $base + ['purpose' => 'transactional'])->assertSessionHasErrors('purpose');
        $template->update(['category' => 'system']);
        $this->post('/admin/notification-campaigns', $base + ['purpose' => 'transactional'])->assertSessionHasNoErrors();
        $this->assertSame(1, NotificationCampaign::query()->count());
    }

    public function test_creating_campaigns_is_throttled(): void
    {
        Queue::fake();
        $this->loginAs('super-admin');
        $this->member('boy');
        $base = ['template_id' => $this->template()->id, 'audience_type' => 'all', 'schedule_type' => 'immediate', 'reason' => 'Check the throttle.'];

        for ($i = 0; $i < 10; $i++) {
            $this->post('/admin/notification-campaigns', $base)->assertStatus(302);
        }
        $this->post('/admin/notification-campaigns', $base)->assertStatus(429);
    }

    public function test_a_campaign_with_nobody_who_can_receive_it_is_refused(): void
    {
        Queue::fake();
        $this->loginAs('super-admin');
        $this->member('girl', [], ['notifications_enabled' => false]);
        $this->member('boy', [], ['promotional_notifications_enabled' => false]);
        $template = $this->template();
        $template->update(['category' => 'system']);
        $base = ['template_id' => $template->id, 'audience_type' => 'all', 'schedule_type' => 'immediate', 'reason' => 'Nobody can receive this one.'];

        $this->post('/admin/notification-campaigns', $base)->assertSessionHasErrors('audience_type');
        // A transactional campaign ignores the offers switch, so the boy can receive it.
        $this->post('/admin/notification-campaigns', $base + ['purpose' => 'transactional'])->assertSessionHasNoErrors();
        $this->assertSame(1, NotificationCampaign::query()->count());
    }

    public function test_recipient_count_follows_the_audience_and_the_purpose(): void
    {
        $this->loginAs('super-admin');
        $this->member('boy', ['is_verified' => true, 'last_seen_at' => now()]);
        $this->member('boy', ['is_verified' => false, 'last_seen_at' => now()->subDays(20)], ['promotional_notifications_enabled' => false]);
        $this->member('girl', ['is_verified' => true, 'last_seen_at' => now()]);
        $this->member('girl', ['is_verified' => true], ['notifications_enabled' => false]);
        $this->member('girl', ['status' => 'suspended']);

        $count = fn (string $query): array => $this->getJson('/admin/notification-campaigns/recipient-count?'.$query)->assertOk()->json();

        $this->assertSame(['count' => 2, 'targeted' => 4], $count('audience_type=all'));
        $this->assertSame(['count' => 3, 'targeted' => 4], $count('audience_type=all&purpose=transactional'));
        $this->assertSame(['count' => 2, 'targeted' => 2], $count('audience_type=boys&purpose=transactional'));
        $this->assertSame(['count' => 1, 'targeted' => 2], $count('audience_type=girls'));
        $this->assertSame(['count' => 2, 'targeted' => 3], $count('audience_type=verified'));
        $this->assertSame(['count' => 1, 'targeted' => 1], $count('audience_type=unverified&purpose=transactional'));
        $this->assertSame(['count' => 2, 'targeted' => 2], $count('audience_type=active'));
        $this->assertSame(['count' => 0, 'targeted' => 2], $count('audience_type=inactive'));
        $this->assertSame(['count' => 1, 'targeted' => 1], $count('audience_type=girls&audience_filters[verification]=verified&audience_filters[activity]=active'));
        $this->getJson('/admin/notification-campaigns/recipient-count?audience_type=everyone')->assertStatus(422);
    }

    public function test_a_transactional_recipient_count_targets_age_locked_members_too(): void
    {
        $this->loginAs('super-admin');
        $locked = $this->member('boy');
        $locked->profile()->first()->update(['date_of_birth' => null]);

        $this->assertSame(['count' => 1, 'targeted' => 1], $this->getJson('/admin/notification-campaigns/recipient-count?audience_type=all&purpose=transactional')->assertOk()->json());
        $this->assertSame(['count' => 0, 'targeted' => 0], $this->getJson('/admin/notification-campaigns/recipient-count?audience_type=all')->assertOk()->json());
    }

    public function test_preview_renders_the_boy_and_girl_variants_for_a_selected_member_or_a_sample(): void
    {
        Storage::fake('public');
        $this->loginAs('super-admin');
        $boy = $this->member('boy', ['name' => 'Arjun Nair']);
        $girl = $this->member('girl', ['name' => 'Meera Das']);
        $template = NotificationTemplate::query()->create([
            'channel' => 'in_app', 'title' => 'Hi {name}', 'message' => 'Base text.', 'message_boys' => 'Boys: {name}, someone is online.',
            'message_girls' => 'Girls: {name}, a call is waiting.', 'deep_link' => '/home',
        ]);

        $this->getJson('/admin/notification-campaigns/preview?template_id='.$template->id.'&user_id='.$boy->id)->assertOk()
            ->assertJsonPath('data.preview', ['title' => 'Hi Arjun', 'message' => 'Boys: Arjun, someone is online.'])
            ->assertJsonPath('data.recipient.id', $boy->id)
            ->assertJsonPath('data.deepLink', '/home');
        $this->getJson('/admin/notification-campaigns/preview?template_id='.$template->id.'&user_id='.$girl->id.'&message_girls=Tuned+for+%7Bname%7D')->assertOk()
            ->assertJsonPath('data.preview.message', 'Tuned for Meera')
            ->assertJsonPath('data.variants.boys.message', 'Boys: Meera, someone is online.');

        $sample = $this->getJson('/admin/notification-campaigns/preview?template_id='.$template->id.'&as=girl')->assertOk();
        $sample->assertJsonPath('data.preview.message', 'Girls: Riya, a call is waiting.')
            ->assertJsonPath('data.variants.base.message', 'Base text.')
            ->assertJsonPath('data.recipient', null);
        $this->assertSame(0, NotificationCampaign::query()->count());
        $this->getJson('/admin/notification-campaigns/preview')->assertStatus(422);
        $this->getJson('/admin/notification-campaigns/preview?template_id='.$template->id.'&deep_link=https://evil.example')->assertStatus(422);
    }

    public function test_history_lists_campaigns_with_counts_and_the_detail_shows_runs_and_skip_reasons(): void
    {
        $this->loginAs('super-admin');
        $user = $this->member('boy');
        $campaign = NotificationCampaign::query()->create([
            'title' => 'History offer', 'message' => 'Offer text.', 'audience_type' => 'all', 'schedule_type' => 'immediate', 'status' => 'completed',
            'purpose' => 'promotional', 'admin_reason' => 'Send the offer so the history has data.',
        ]);
        $run = $campaign->runs()->create(['scheduled_for' => now(), 'status' => 'completed', 'recipient_count' => 2]);
        foreach ([['stored', 'accepted', null], ['stored', 'queued', null], ['skipped', 'skipped', 'frequency_cap'], ['skipped', 'skipped', 'frequency_cap'], ['skipped', 'skipped', 'promo_opt_out']] as [$inApp, $push, $reason]) {
            NotificationDelivery::query()->create([
                'user_id' => $this->member('boy')->id, 'campaign_id' => $campaign->id, 'campaign_run_id' => $run->id, 'source' => 'campaign',
                'in_app_status' => $inApp, 'push_status' => $push, 'skip_reason' => $reason, 'opened_at' => $push === 'accepted' ? now() : null,
            ]);
        }
        NotificationCampaign::query()->create(['title' => 'Old', 'message' => 'Old text.', 'audience_type' => 'all', 'schedule_type' => 'immediate', 'status' => 'cancelled', 'admin_reason' => 'An older cancelled campaign.']);

        $this->getJson('/admin/notification-campaigns')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.stats', ['recipients' => 5, 'stored' => 2, 'skipped' => 3, 'queued' => 1, 'accepted' => 1, 'failed' => 0, 'pushSkipped' => 0, 'opened' => 1, 'clicked' => 0])
            ->assertJsonPath('meta.total', 2);
        $this->getJson('/admin/notification-campaigns?status=cancelled')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/admin/notification-campaigns?status=bogus')->assertStatus(422);

        $this->getJson('/admin/notification-campaigns/'.$campaign->id)->assertOk()
            ->assertJsonPath('data.campaign.title', 'History offer')
            ->assertJsonPath('data.runs.0.stats.accepted', 1)
            ->assertJsonPath('data.skipReasons', ['frequency_cap' => 2, 'promo_opt_out' => 1]);
        $this->getJson('/admin/notification-campaigns/999999')->assertNotFound();
    }

    public function test_campaign_routes_are_denied_without_the_template_permission(): void
    {
        $this->loginAs('operations-admin');
        $template = $this->template();
        $campaign = NotificationCampaign::query()->create(['title' => 'Old', 'message' => 'Old text.', 'audience_type' => 'all', 'schedule_type' => 'immediate', 'status' => 'queued', 'admin_reason' => 'A campaign nobody may touch.']);

        $this->getJson('/admin/notification-campaigns')->assertForbidden();
        $this->getJson('/admin/notification-campaigns/'.$campaign->id)->assertForbidden();
        $this->getJson('/admin/notification-campaigns/preview?template_id='.$template->id)->assertForbidden();
        $this->getJson('/admin/notification-campaigns/recipient-count?audience_type=all')->assertForbidden();
        $this->postJson('/admin/notification-campaigns', ['template_id' => $template->id, 'audience_type' => 'all', 'schedule_type' => 'immediate', 'reason' => 'Unauthorized send attempt.'])->assertForbidden();
        $this->patchJson('/admin/notification-campaigns/'.$campaign->id.'/cancel', ['reason' => 'Unauthorized cancel attempt.'])->assertForbidden();
        $this->assertSame('queued', $campaign->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $user
     * @param  array<string, mixed>  $profile
     */
    private function member(string $type, array $user = [], array $profile = []): User
    {
        $member = User::factory()->create($user + ['status' => 'active']);
        $member->profile()->create(['account_type' => $type])->forceFill($profile + ['notifications_enabled' => true])->save();

        return $member;
    }

    private function template(): NotificationTemplate
    {
        return NotificationTemplate::query()->create(['channel' => 'in_app', 'title' => 'A template', 'message' => 'Template text.']);
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Campaign Admin',
            'email' => $roleSlug.'@campaign.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
