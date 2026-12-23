<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Jobs\SendNotificationPush;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\PushDevice;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Notifications\NotificationPushPayload;
use App\Services\Referrals\ReferralActionRejected;
use App\Services\Referrals\ReferralRewardNotifier;
use App\Services\Referrals\ReferralRewardService;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

/** The referrer is told (inbox and push) when a reward is under review, credited or not approved, only after commit and with generic push text. */
final class ReferralRewardNotificationTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    private const ADMIN_NOTE = 'Internal reason: looks like a self referral from the same flat.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
        $this->seed(NotificationTemplateSeeder::class);
        config(['services.fcm.enabled' => true]);
        Queue::fake();
    }

    private function device(User $user): void
    {
        $token = $user->createToken('app')->accessToken;
        PushDevice::query()->create([
            'user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_pad((string) $user->id, 20, 'A'), 'platform' => 'android', 'last_seen_at' => now(),
        ]);
    }

    /** A referral whose friend (named "Rahul Mehta") paid Rs 500 and was evaluated: the reward is pending. */
    private function pending(): Referral
    {
        $referral = $this->referral($this->boy('Referrer'), $this->boy('Rahul Mehta'));
        $this->device($referral->referrer);
        $this->paid($referral->referred, 50000);
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));

        return $referral;
    }

    /** @return Collection<int, UserNotification> */
    private function inbox(User $user)
    {
        return UserNotification::query()->where('user_id', $user->id)->orderBy('id')->get();
    }

    public function test_a_new_reward_notifies_the_referrer_that_it_is_under_review(): void
    {
        $referral = $this->pending();
        $reward = $this->reward($referral);

        $row = $this->inbox($referral->referrer)->sole();
        $this->assertSame('referral.reward_pending', $row->type);
        $this->assertSame('referral_reward_pending', $row->template_key);
        $this->assertSame('referral-reward:'.$reward->id.':pending', $row->dedupe_key);
        $this->assertSame('/referrals', $row->data['link']);
        $this->assertSame('Referral reward under review', $row->title);
        $this->assertSame('Rahul M. reached the goal. Your 500 bonus coins are under review.', $row->message);
        $this->assertSame(0, $this->inbox($referral->referred)->count());

        $delivery = NotificationDelivery::query()->where('user_id', $referral->referrer_user_id)->sole();
        $this->assertSame('queued', $delivery->push_status);
        Queue::assertPushed(SendNotificationPush::class, 1);

        $payload = json_encode(app(NotificationPushPayload::class)->forDelivery($delivery, $row, true), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Your referral reward is being reviewed', $payload);
        foreach (['500', 'Rahul', 'Mehta', 'admin_approval_required'] as $secret) {
            $this->assertStringNotContainsString($secret, $payload);
        }
    }

    public function test_re_evaluating_a_pending_reward_never_notifies_again(): void
    {
        $referral = $this->pending();

        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral, 'sweep'));

        $this->assertSame(1, $this->inbox($referral->referrer)->count());
        $this->assertSame(1, NotificationDelivery::query()->count());
    }

    public function test_approval_notifies_once_with_the_coins_and_a_generic_push(): void
    {
        $referral = $this->pending();
        $reward = $this->reward($referral);

        $this->approveReward($referral);
        try {
            app(ReferralRewardService::class)->approve($reward, $this->admin(), 'Again.');
        } catch (ReferralActionRejected) {
            // The second approval is refused and must not notify.
        }

        $rows = $this->inbox($referral->referrer);
        $this->assertSame(['referral.reward_pending', 'referral.reward_approved'], $rows->pluck('type')->all());
        $approved = $rows->last();
        $this->assertSame('referral-reward:'.$reward->id.':approved', $approved->dedupe_key);
        $this->assertSame('Referral reward added', $approved->title);
        $this->assertSame('500 bonus coins for inviting Rahul M. were added to your wallet.', $approved->message);
        $this->assertSame('/referrals', $approved->data['link']);
        $this->assertSame(500, $this->coins($referral->referrer));

        $delivery = NotificationDelivery::query()->where('template_key', 'referral_reward_approved')->sole();
        $payload = json_encode(app(NotificationPushPayload::class)->forDelivery($delivery, $approved, true), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Your referral bonus coins were added', $payload);
        $this->assertStringNotContainsString('500', $payload);
        $this->assertStringNotContainsString('Rahul', $payload);
    }

    public function test_rejection_notifies_without_the_admin_note_and_moves_no_money(): void
    {
        $referral = $this->pending();
        $reward = $this->reward($referral);

        app(ReferralRewardService::class)->void($reward, $this->admin(), self::ADMIN_NOTE);

        $rows = $this->inbox($referral->referrer);
        $this->assertSame(['referral.reward_pending', 'referral.reward_rejected'], $rows->pluck('type')->all());
        $rejected = $rows->last();
        $this->assertSame('referral-reward:'.$reward->id.':rejected', $rejected->dedupe_key);
        $this->assertSame('Referral reward not approved', $rejected->title);
        $this->assertSame('Your referral reward for Rahul M. was not approved. Contact support if you have questions.', $rejected->message);
        $this->assertStringNotContainsString('self referral', json_encode($rejected->toArray(), JSON_THROW_ON_ERROR));
        $this->assertSame(0, $this->coins($referral->referrer));

        $delivery = NotificationDelivery::query()->where('template_key', 'referral_reward_rejected')->sole();
        $payload = json_encode(app(NotificationPushPayload::class)->forDelivery($delivery, $rejected, true), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('There is an update on your referral reward', $payload);
        $this->assertStringNotContainsString('self referral', $payload);
        $this->assertStringNotContainsString('Rahul', $payload);
    }

    public function test_nothing_is_sent_before_the_money_transaction_commits(): void
    {
        $referral = $this->pending();
        $reward = $this->reward($referral);
        $admin = $this->admin();
        $queuedBefore = NotificationDelivery::query()->count();
        $during = null;

        DB::transaction(function () use ($reward, $admin, &$during): void {
            app(ReferralRewardService::class)->approve($reward, $admin, 'Approved.');
            $during = UserNotification::query()->where('template_key', 'referral_reward_approved')->count();
        });

        $this->assertSame(0, $during, 'the approved notification ran inside the money transaction');
        $this->assertSame(1, UserNotification::query()->where('template_key', 'referral_reward_approved')->count());
        $this->assertSame($queuedBefore + 1, NotificationDelivery::query()->count());
    }

    public function test_a_rollback_drops_the_notification_and_the_reward_stays_pending(): void
    {
        $referral = $this->pending();
        $reward = $this->reward($referral);
        $admin = $this->admin();

        DB::beginTransaction();
        app(ReferralRewardService::class)->approve($reward, $admin, 'Approved.');
        DB::rollBack();

        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->fresh()->status);
        $this->assertSame(0, $this->coins($referral->referrer));
        $this->assertSame(0, UserNotification::query()->where('template_key', 'referral_reward_approved')->count());
    }

    public function test_the_master_switch_and_a_disabled_template_are_respected_without_touching_the_money(): void
    {
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();
        $referral = $this->pending();

        $this->assertSame(0, $this->inbox($referral->referrer)->count());
        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($referral)->status);

        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => true])->save();
        NotificationTemplate::query()->where('key', 'referral_reward_approved')->update(['enabled' => false]);
        $this->approveReward($referral);

        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame(0, $this->inbox($referral->referrer)->where('template_key', 'referral_reward_approved')->count());
    }

    public function test_a_failing_notification_never_breaks_the_credit(): void
    {
        Exceptions::fake();
        $referral = $this->pending();
        $this->app->bind(ReferralRewardNotifier::class, static fn () => throw new RuntimeException('push down'));

        $this->approveReward($referral);

        $this->assertSame(ReferralReward::CREDITED, $this->reward($referral)->status);
        $this->assertSame(500, $this->coins($referral->referrer));
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'push down');
    }
}
