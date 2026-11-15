<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Jobs\DeliverNotificationCampaign;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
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
        Queue::assertNothingPushed();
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
