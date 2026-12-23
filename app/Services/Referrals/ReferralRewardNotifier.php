<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Models\ReferralReward;
use App\Services\Notifications\AutomaticNotificationDispatcher;
use App\Services\Notifications\AutomaticNotificationKeys;
use Throwable;

/**
 * Tells the referrer, by inbox row and push, that a referral reward is under review, credited or not approved.
 * Called only after the transaction that decided the reward has committed (ReferralRewardService registers it with
 * DB::afterCommit), so no notification work ever runs inside a money write. It re-reads the reward, never throws into
 * the caller, and repeats are harmless: the dedupe key referral-reward:{id}:{state} stores one inbox row per state.
 * The push text is fixed and generic (see NotificationPushPayload); the inbox text names the friend by first name and
 * the coins, never the admin's note or any reason.
 */
final class ReferralRewardNotifier
{
    public function __construct(private readonly AutomaticNotificationDispatcher $dispatcher) {}

    public function pending(int $rewardId): void
    {
        $this->send($rewardId, 'pending', AutomaticNotificationKeys::REFERRAL_REWARD_PENDING, [ReferralReward::PENDING_REVIEW]);
    }

    public function approved(int $rewardId): void
    {
        $this->send($rewardId, 'approved', AutomaticNotificationKeys::REFERRAL_REWARD_APPROVED, [ReferralReward::CREDITED, ReferralReward::REVERSED]);
    }

    public function rejected(int $rewardId): void
    {
        $this->send($rewardId, 'rejected', AutomaticNotificationKeys::REFERRAL_REWARD_REJECTED, [ReferralReward::VOIDED]);
    }

    /** @param list<string> $statuses statuses in which this message is still true */
    private function send(int $rewardId, string $state, string $key, array $statuses): void
    {
        try {
            $reward = ReferralReward::query()->with('referral.referred:id,name')->find($rewardId);
            if ($reward === null) {
                return;
            }
            // The state moved on before this ran (for example approved right after creation): the old message would be wrong.
            // A pending notice is still true after a decision because the member really did wait; only skip when never reviewed.
            if ($state !== 'pending' && ! in_array($reward->status, $statuses, true)) {
                return;
            }

            $this->dispatcher->send(
                $key,
                (int) $reward->referrer_user_id,
                [
                    'friend' => ReferralSummaryPresenter::displayName($reward->referral?->referred?->name),
                    'coins' => (int) $reward->coins,
                ],
                ['referral_reward_id' => $reward->getKey(), 'link' => '/referrals'],
                'referral-reward:'.$reward->getKey().':'.$state,
                null,
                false,
                null,
                [
                    'title' => 'notifications.referral_reward_'.$state.'.title',
                    'message' => 'notifications.referral_reward_'.$state.'.message',
                ],
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
