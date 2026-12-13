<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\DispatchNotificationCampaigns;
use App\Jobs\DeliverNotificationCampaign;
use App\Jobs\SendNotificationPush;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationCampaign;
use App\Models\NotificationCampaignRun;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Notifications\CampaignAudience;
use App\Services\Notifications\CampaignDeliveryGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class CampaignDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_audience_selects_the_right_members(): void
    {
        $boyVerifiedActive = $this->member('boy', ['is_verified' => true, 'last_seen_at' => now()->subDay()]);
        $girlUnverifiedInactive = $this->member('girl', ['is_verified' => false, 'last_seen_at' => now()->subDays(30)]);
        $girlVerifiedNeverSeen = $this->member('girl', ['is_verified' => true, 'last_seen_at' => null]);
        $this->member('boy', ['status' => 'suspended']);
        $audience = new CampaignAudience;

        $ids = fn (array $input): array => $audience->query(CampaignAudience::normalize($input))->pluck('users.id')->sort()->values()->all();

        $this->assertSame([$boyVerifiedActive->id, $girlUnverifiedInactive->id, $girlVerifiedNeverSeen->id], $ids(['audience_type' => 'all']));
        $this->assertSame([$boyVerifiedActive->id], $ids(['audience_type' => 'boys']));
        $this->assertSame([$girlUnverifiedInactive->id, $girlVerifiedNeverSeen->id], $ids(['audience_type' => 'girls']));
        $this->assertSame([$boyVerifiedActive->id, $girlVerifiedNeverSeen->id], $ids(['audience_type' => 'verified']));
        $this->assertSame([$girlUnverifiedInactive->id], $ids(['audience_type' => 'unverified']));
        $this->assertSame([$boyVerifiedActive->id], $ids(['audience_type' => 'active']));
        $this->assertSame([$girlUnverifiedInactive->id, $girlVerifiedNeverSeen->id], $ids(['audience_type' => 'inactive']));
        $this->assertSame([$girlVerifiedNeverSeen->id], $ids(['audience_type' => 'girls', 'audience_filters' => ['verification' => 'verified']]));
        $both = [$boyVerifiedActive->id, $girlUnverifiedInactive->id];
        sort($both);
        $this->assertSame($both, $ids(['audience_type' => 'individual', 'target_user_ids' => [$girlUnverifiedInactive->id, $boyVerifiedActive->id]]));
        $this->assertSame([$girlVerifiedNeverSeen->id], $ids(['audience_type' => 'individual', 'target_user_ids' => [$girlVerifiedNeverSeen->id]]));
    }

    public function test_a_run_stores_an_inbox_row_and_a_delivery_row_and_queues_the_push_on_the_bulk_queue(): void
    {
        Queue::fake();
        config(['services.fcm.enabled' => true]);
        $withDevice = $this->member('boy');
        $withoutDevice = $this->member('girl');
        $this->device($withDevice);
        $template = $this->template(['key' => 'special_discount', 'deep_link' => '/wallet']);
        [$campaign, $run] = $this->campaign(['template_id' => $template->id, 'deep_link' => '/wallet', 'image_path' => 'notification-images/promo.png']);

        (new DeliverNotificationCampaign($run->id))->handle();

        $this->assertDatabaseCount('user_notifications', 2);
        $row = DB::table('user_notifications')->where('user_id', $withDevice->id)->first();
        $this->assertSame($run->id, (int) $row->campaign_run_id);
        $this->assertSame('special_discount', $row->template_key);
        $data = json_decode((string) $row->data, true);
        $this->assertSame('/wallet', $data['link']);
        $this->assertStringContainsString('notification-images/promo.png', $data['image_url']);

        $queued = NotificationDelivery::query()->where('user_id', $withDevice->id)->firstOrFail();
        $this->assertSame('campaign', $queued->source);
        $this->assertSame('stored', $queued->in_app_status);
        $this->assertSame('queued', $queued->push_status);
        $this->assertSame($campaign->id, $queued->campaign_id);
        $this->assertSame((int) $row->id, $queued->user_notification_id);

        $noDevice = NotificationDelivery::query()->where('user_id', $withoutDevice->id)->firstOrFail();
        $this->assertSame('stored', $noDevice->in_app_status);
        $this->assertSame('skipped', $noDevice->push_status);
        $this->assertSame('no_device', $noDevice->skip_reason);

        Queue::assertPushed(SendNotificationPush::class, fn (SendNotificationPush $job): bool => $job->deliveryIds === [$queued->id]
            && $job->source === 'campaign' && $job->queue === 'push-bulk');
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(2, $run->fresh()->recipient_count);
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    public function test_with_push_off_the_notification_is_still_stored_and_the_push_is_recorded_as_skipped(): void
    {
        Queue::fake();
        config(['services.fcm.enabled' => false]);
        $user = $this->member('boy');
        $this->device($user);
        [, $run] = $this->campaign();

        (new DeliverNotificationCampaign($run->id))->handle();

        $delivery = NotificationDelivery::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('stored', $delivery->in_app_status);
        $this->assertSame('fcm_disabled', $delivery->skip_reason);
        Queue::assertNotPushed(SendNotificationPush::class);
    }

    public function test_campaigns_never_consult_the_automatic_controls(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false, 'boys_enabled' => false, 'girls_enabled' => false])->save();
        [, $run] = $this->campaign();

        (new DeliverNotificationCampaign($run->id))->handle();

        $this->assertSame(2, DB::table('user_notifications')->whereIn('user_id', [$boy->id, $girl->id])->count());
        $this->assertSame(0, NotificationDelivery::query()->where('in_app_status', 'skipped')->count());
    }

    public function test_the_member_switches_decide_and_the_offers_switch_only_stops_promotional_campaigns(): void
    {
        $inboxOff = $this->member('boy', [], ['notifications_enabled' => false]);
        $offersOff = $this->member('girl', [], ['promotional_notifications_enabled' => false]);
        $normal = $this->member('girl');

        [, $promo] = $this->campaign(['purpose' => 'promotional']);
        (new DeliverNotificationCampaign($promo->id))->handle();
        $this->assertSame('user_opted_out', $this->delivery($promo, $inboxOff)->skip_reason);
        $this->assertSame('promo_opt_out', $this->delivery($promo, $offersOff)->skip_reason);
        $this->assertSame('stored', $this->delivery($promo, $normal)->in_app_status);

        [, $transactional] = $this->campaign(['purpose' => 'transactional', 'title' => 'Terms updated']);
        (new DeliverNotificationCampaign($transactional->id))->handle();
        $this->assertSame('user_opted_out', $this->delivery($transactional, $inboxOff)->skip_reason);
        $this->assertSame('stored', $this->delivery($transactional, $offersOff)->in_app_status);
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $inboxOff->id)->count());
    }

    public function test_the_promotional_frequency_cap_stops_a_fourth_notification_within_24_hours(): void
    {
        $user = $this->member('boy');
        foreach ([1, 2, 3] as $n) {
            [, $run] = $this->campaign(['title' => "Offer $n"]);
            (new DeliverNotificationCampaign($run->id))->handle();
            $this->assertSame('stored', $this->delivery($run, $user)->in_app_status);
        }

        [, $fourth] = $this->campaign(['title' => 'Offer 4']);
        (new DeliverNotificationCampaign($fourth->id))->handle();
        $this->assertSame('frequency_cap', $this->delivery($fourth, $user)->skip_reason);

        [, $raised] = $this->campaign(['title' => 'Offer 5', 'frequency_cap_per_day' => 5]);
        (new DeliverNotificationCampaign($raised->id))->handle();
        $this->assertSame('stored', $this->delivery($raised, $user)->in_app_status);

        // 24 hours later the earlier ones no longer count.
        Carbon::setTestNow(now()->addHours(25));
        [, $next] = $this->campaign(['title' => 'Offer 6']);
        (new DeliverNotificationCampaign($next->id))->handle();
        $this->assertSame('stored', $this->delivery($next, $user)->in_app_status);
    }

    public function test_the_same_template_is_not_sent_to_the_same_member_again_within_the_window(): void
    {
        $user = $this->member('girl');
        $template = $this->template();
        [, $first] = $this->campaign(['template_id' => $template->id, 'dedupe_hours' => 6]);
        [, $second] = $this->campaign(['template_id' => $template->id, 'dedupe_hours' => 6]);
        [, $other] = $this->campaign(['template_id' => $this->template(['title' => 'Another'])->id, 'dedupe_hours' => 6]);

        (new DeliverNotificationCampaign($first->id))->handle();
        (new DeliverNotificationCampaign($second->id))->handle();
        (new DeliverNotificationCampaign($other->id))->handle();

        $this->assertSame('stored', $this->delivery($first, $user)->in_app_status);
        $this->assertSame('duplicate', $this->delivery($second, $user)->skip_reason);
        $this->assertSame('stored', $this->delivery($other, $user)->in_app_status);

        Carbon::setTestNow(now()->addHours(7));
        [, $later] = $this->campaign(['template_id' => $template->id, 'dedupe_hours' => 6]);
        (new DeliverNotificationCampaign($later->id))->handle();
        $this->assertSame('stored', $this->delivery($later, $user)->in_app_status);
    }

    public function test_a_retry_does_not_duplicate_inbox_or_delivery_rows(): void
    {
        $this->member('boy');
        $this->member('girl', [], ['notifications_enabled' => false]);
        [, $run] = $this->campaign();

        (new DeliverNotificationCampaign($run->id))->handle();
        NotificationCampaignRun::query()->whereKey($run->id)->update(['status' => 'queued']);
        (new DeliverNotificationCampaign($run->id))->handle();

        $this->assertSame(1, DB::table('user_notifications')->count());
        $this->assertSame(2, NotificationDelivery::query()->count());
    }

    public function test_a_rerun_inserts_and_pushes_nothing_twice_and_the_unique_index_refuses_a_second_row(): void
    {
        Queue::fake();
        config(['services.fcm.enabled' => true]);
        $user = $this->member('boy');
        $this->device($user);
        [, $run] = $this->campaign();

        (new DeliverNotificationCampaign($run->id))->handle();
        NotificationCampaignRun::query()->whereKey($run->id)->update(['status' => 'queued']); // a retry of the same run
        (new DeliverNotificationCampaign($run->id))->handle();

        $this->assertSame(1, NotificationDelivery::query()->where('campaign_run_id', $run->id)->count());
        Queue::assertPushed(SendNotificationPush::class, 1);
        $this->assertSame(0, DB::table('notification_deliveries')->insertOrIgnore([
            'user_id' => $user->id, 'campaign_run_id' => $run->id, 'source' => 'campaign', 'in_app_status' => 'stored', 'push_status' => 'queued',
        ]));
    }

    public function test_a_lost_push_dispatch_is_redispatched_by_the_next_execution_once_it_is_stale(): void
    {
        Queue::fake();
        config(['services.fcm.enabled' => true]);
        $user = $this->member('boy');
        $this->device($user);
        [, $run] = $this->campaign();
        (new DeliverNotificationCampaign($run->id))->handle();
        Queue::assertPushed(SendNotificationPush::class, 1);
        $delivery = $this->delivery($run, $user);

        // Fresh: a retry does not dispatch it again.
        NotificationCampaignRun::query()->whereKey($run->id)->update(['status' => 'queued']);
        (new DeliverNotificationCampaign($run->id))->handle();
        Queue::assertPushed(SendNotificationPush::class, 1);

        // Stale (the first dispatch was lost): the next execution dispatches it again and restarts its clock.
        NotificationDelivery::query()->whereKey($delivery->id)->update(['queued_at' => now()->subMinutes(10)]);
        NotificationCampaignRun::query()->whereKey($run->id)->update(['status' => 'queued']);
        (new DeliverNotificationCampaign($run->id))->handle();
        Queue::assertPushed(SendNotificationPush::class, 2);
        $this->assertTrue($delivery->fresh()->queued_at->greaterThan(now()->subMinute()));
    }

    public function test_leftover_queued_rows_are_redispatched_before_the_run_is_completed(): void
    {
        Queue::fake();
        config(['services.fcm.enabled' => true]);
        $user = $this->member('boy');
        $this->device($user);
        [, $run] = $this->campaign();
        (new DeliverNotificationCampaign($run->id))->handle();
        Queue::assertPushed(SendNotificationPush::class, 1);

        // The dispatch of an earlier execution was lost; the run is picked up once more and closes.
        NotificationDelivery::query()->where('campaign_run_id', $run->id)->update(['queued_at' => now()->subMinutes(2)]);
        NotificationCampaignRun::query()->whereKey($run->id)->update(['status' => 'queued']);
        (new DeliverNotificationCampaign($run->id))->handle();

        $this->assertSame('completed', $run->fresh()->status);
        Queue::assertPushed(SendNotificationPush::class, 2);
    }

    public function test_campaign_pushes_go_out_in_small_batches(): void
    {
        Queue::fake();
        config(['services.fcm.enabled' => true]);
        foreach (range(1, 30) as $i) {
            $this->device($this->member('boy'));
        }
        [, $run] = $this->campaign();

        (new DeliverNotificationCampaign($run->id))->handle();

        $this->assertSame(25, SendNotificationPush::CAMPAIGN_BATCH);
        Queue::assertPushed(SendNotificationPush::class, 2);
        Queue::assertPushed(SendNotificationPush::class, fn (SendNotificationPush $job): bool => count($job->deliveryIds) === 25);
        Queue::assertPushed(SendNotificationPush::class, fn (SendNotificationPush $job): bool => count($job->deliveryIds) === 5);
    }

    public function test_a_quiet_hours_window_longer_than_12_hours_still_delivers_after_it(): void
    {
        // 23.5 hour window: the wait is far beyond 12 hours, so the job's retry deadline must outlast it.
        Carbon::setTestNow(Carbon::parse('2026-12-12 19:30:30', 'UTC')); // 01:00:30 in Asia/Kolkata
        $this->member('boy');
        [$campaign, $run] = $this->campaign(['quiet_hours_start' => '01:00', 'quiet_hours_end' => '00:30']);
        $wait = (new CampaignDeliveryGuard)->quietHoursDelaySeconds($campaign);
        $this->assertGreaterThan(12 * 3600, $wait);

        $job = new DeliverNotificationCampaign($run->id);
        $job->handle();
        $this->assertSame('queued', $run->fresh()->status);
        $this->assertGreaterThan(now()->addSeconds($wait)->addHour()->timestamp, $job->retryUntil()->getTimestamp());

        Carbon::setTestNow(now()->addSeconds($wait + 1));
        (new DeliverNotificationCampaign($run->id))->handle();
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertDatabaseCount('user_notifications', 1);
    }

    public function test_a_long_run_saves_its_position_and_finishes_in_the_next_execution(): void
    {
        Queue::fake();
        $this->member('boy');
        $this->member('girl');
        [, $run] = $this->campaign();

        (new DeliverNotificationCampaign($run->id))->withBudget(-1)->handle();
        $this->assertSame('sending', $run->fresh()->status);
        $this->assertSame(2, NotificationDelivery::query()->where('campaign_run_id', $run->id)->count());

        (new DeliverNotificationCampaign($run->id))->handle();
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(2, $run->fresh()->recipient_count);
        $this->assertSame(2, NotificationDelivery::query()->where('campaign_run_id', $run->id)->count());
        $this->assertLessThan(90, (new DeliverNotificationCampaign($run->id))->timeout, 'Must stay below the queue retry_after.');
    }

    public function test_quiet_hours_delay_the_run_to_the_end_of_the_window_in_the_configured_timezone(): void
    {
        $guard = new CampaignDeliveryGuard;
        $campaign = new NotificationCampaign(['quiet_hours_start' => '22:00', 'quiet_hours_end' => '08:00']);

        // 17:00 UTC is 22:30 in Asia/Kolkata: inside the window, 9.5 hours to 08:00.
        $this->assertSame(34200, $guard->quietHoursDelaySeconds($campaign, Carbon::parse('2026-12-12 17:00:00', 'UTC')));
        // 23:00 UTC is 04:30 the next morning: still inside, 3.5 hours left.
        $this->assertSame(12600, $guard->quietHoursDelaySeconds($campaign, Carbon::parse('2026-12-12 23:00:00', 'UTC')));
        // 06:00 UTC is 11:30: outside.
        $this->assertSame(0, $guard->quietHoursDelaySeconds($campaign, Carbon::parse('2026-12-12 06:00:00', 'UTC')));
        $this->assertSame(0, $guard->quietHoursDelaySeconds(new NotificationCampaign, Carbon::parse('2026-12-12 17:00:00', 'UTC')));

        config(['notifications.quiet_hours_timezone' => 'UTC']);
        $this->assertSame(0, $guard->quietHoursDelaySeconds($campaign, Carbon::parse('2026-12-12 17:00:00', 'UTC')));
        $this->assertSame(3600, $guard->quietHoursDelaySeconds($campaign, Carbon::parse('2026-12-12 07:00:00', 'UTC')));
    }

    public function test_a_run_inside_the_quiet_hours_sends_nothing_yet(): void
    {
        $this->member('boy');
        Carbon::setTestNow(Carbon::parse('2026-12-12 17:00:00', 'UTC'));
        [, $run] = $this->campaign(['quiet_hours_start' => '22:00', 'quiet_hours_end' => '08:00']);

        (new DeliverNotificationCampaign($run->id))->handle();

        $this->assertSame('queued', $run->fresh()->status);
        $this->assertDatabaseCount('user_notifications', 0);
        $this->assertDatabaseCount('notification_deliveries', 0);

        Carbon::setTestNow(Carbon::parse('2026-12-13 03:00:00', 'UTC'));
        (new DeliverNotificationCampaign($run->id))->handle();
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertDatabaseCount('user_notifications', 1);
    }

    public function test_an_expired_campaign_sends_nothing_and_a_live_one_stamps_the_expiry_on_the_inbox_row(): void
    {
        $user = $this->member('boy');
        [$expired, $expiredRun] = $this->campaign(['expires_at' => now()->subMinute()]);
        (new DeliverNotificationCampaign($expiredRun->id))->handle();
        $this->assertSame('expired', $expiredRun->fresh()->status);
        $this->assertSame('expired', $expired->fresh()->status);
        $this->assertDatabaseCount('user_notifications', 0);

        $expiry = now()->addDays(2)->startOfSecond();
        [, $liveRun] = $this->campaign(['expires_at' => $expiry]);
        (new DeliverNotificationCampaign($liveRun->id))->handle();
        $row = DB::table('user_notifications')->where('user_id', $user->id)->first();
        $this->assertSame($expiry->format('Y-m-d H:i:s'), Carbon::parse($row->expires_at)->format('Y-m-d H:i:s'));
    }

    public function test_boy_and_girl_get_their_own_variant_and_the_name_is_filled(): void
    {
        $boy = $this->member('boy', ['name' => 'Arjun Nair']);
        $girl = $this->member('girl', ['name' => 'Meera Das']);
        $other = $this->member('boy', ['name' => 'Kabir Rao']);
        [, $run] = $this->campaign([
            'title' => 'Hi {name}', 'message' => 'Base for {name}',
            'title_boys' => 'Hey {name}', 'message_boys' => 'Boys: {name}, new girls are online.',
            'title_girls' => null, 'message_girls' => 'Girls: {name}, new calls are waiting.',
        ]);

        (new DeliverNotificationCampaign($run->id))->handle();

        $text = fn (User $user): object => DB::table('user_notifications')->where('user_id', $user->id)->first();
        $this->assertSame('Hey Arjun', $text($boy)->title);
        $this->assertSame('Boys: Arjun, new girls are online.', $text($boy)->message);
        $this->assertSame('Hi Meera', $text($girl)->title);
        $this->assertSame('Girls: Meera, new calls are waiting.', $text($girl)->message);
        $this->assertSame('Hey Kabir', $text($other)->title);
    }

    public function test_the_dispatch_command_queues_due_runs_and_expires_campaigns_past_their_expiry(): void
    {
        Queue::fake();
        $due = NotificationCampaign::query()->create($this->attributes(['status' => 'scheduled', 'schedule_type' => 'once', 'next_run_at' => now()->subMinute()]));
        $lapsed = NotificationCampaign::query()->create($this->attributes([
            'status' => 'scheduled', 'schedule_type' => 'daily', 'next_run_at' => now()->subMinute(), 'expires_at' => now()->subSecond(),
        ]));
        $future = NotificationCampaign::query()->create($this->attributes(['status' => 'scheduled', 'schedule_type' => 'once', 'next_run_at' => now()->addHour()]));

        $this->artisan(DispatchNotificationCampaigns::class)->assertSuccessful();

        $this->assertSame(1, $due->runs()->count());
        $this->assertSame('queued', $due->fresh()->status);
        $this->assertSame('expired', $lapsed->fresh()->status);
        $this->assertNull($lapsed->fresh()->next_run_at);
        $this->assertSame(0, $lapsed->runs()->count());
        $this->assertSame(0, $future->runs()->count());
        Queue::assertPushed(DeliverNotificationCampaign::class, 1);
    }

    public function test_a_cancelled_campaign_delivers_nothing(): void
    {
        $this->member('boy');
        [$campaign, $run] = $this->campaign(['status' => 'cancelled']);

        (new DeliverNotificationCampaign($run->id))->handle();

        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertDatabaseCount('user_notifications', 0);
        $this->assertSame('cancelled', $campaign->fresh()->status);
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

    private function device(User $user): void
    {
        $token = $user->createToken('app')->accessToken;
        PushDevice::query()->create(['user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_repeat('a', 24).$user->id, 'platform' => 'android', 'last_seen_at' => now()]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function template(array $attributes = []): NotificationTemplate
    {
        return NotificationTemplate::query()->create($attributes + ['channel' => 'in_app', 'title' => 'A template', 'message' => 'Template text.']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: NotificationCampaign, 1: NotificationCampaignRun}
     */
    private function campaign(array $attributes = []): array
    {
        $campaign = NotificationCampaign::query()->create($this->attributes($attributes));
        $run = $campaign->runs()->create(['scheduled_for' => now(), 'status' => 'queued']);

        return [$campaign, $run];
    }

    /** @param  array<string, mixed>  $attributes */
    private function attributes(array $attributes = []): array
    {
        return $attributes + [
            'title' => 'Service update', 'message' => 'A service message.', 'audience_type' => 'all',
            'schedule_type' => 'immediate', 'status' => 'queued', 'purpose' => 'promotional',
            'admin_reason' => 'Send a reviewed notification to the test members.',
        ];
    }

    private function delivery(NotificationCampaignRun $run, User $user): NotificationDelivery
    {
        return NotificationDelivery::query()->where('campaign_run_id', $run->id)->where('user_id', $user->id)->firstOrFail();
    }
}
