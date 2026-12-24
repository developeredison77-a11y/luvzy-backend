<?php

declare(strict_types=1);

namespace App\Services\Notifications;

/**
 * The 46 default notification templates: 12 automatic (fired by real events or by an admin button) and 34 campaign
 * (admin-controlled). Seeded once by NotificationTemplateSeeder; the admin may edit them afterwards.
 *
 * Decisions (2026-12-12): "Call Request" (#13) is the automatic `incoming_call`; the New Message text is fully generic.
 * Deep links come from the server allowlist (see NotificationPushPayload::LINK_PATTERN).
 */
final class NotificationTemplateCatalog
{
    /**
     * key, category, kind, purpose, title, message, placeholders, deep_link, sort_order
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: list<string>, 7: string, 8: int}>
     */
    private const ROWS = [
        ['someone_online', 'requested', 'campaign', 'promotional', 'Someone is online', 'Someone is online now and waiting for you.', [], '/home', 1],
        ['exclusive_coin_offer', 'requested', 'campaign', 'promotional', 'Exclusive coin offer', 'Personalized special offers for coin purchases.', [], '/wallet', 2],
        ['featured_girl_active', 'requested', 'campaign', 'promotional', 'Featured girl is active', 'A featured girl is active now. Discover her profile and connect.', [], '/home', 3],
        ['image_notification', 'requested', 'campaign', 'promotional', 'Something new for you', 'Take a look at what is new on LUVZY.', [], '/home', 4],
        ['custom_message', 'requested', 'campaign', 'promotional', 'A message from LUVZY', 'Write your own personalized message here.', ['name'], '/notifications', 5],
        ['new_like', 'engagement', 'campaign', 'promotional', 'New like', 'Someone liked your profile.', [], '/notifications', 6],
        ['profile_visit', 'engagement', 'campaign', 'promotional', 'Profile visit', 'Someone visited your profile.', [], '/notifications', 7],
        ['new_follower', 'engagement', 'campaign', 'promotional', 'New follower', 'You have a new follower.', [], '/notifications', 8],
        ['new_story', 'engagement', 'campaign', 'promotional', 'New story', 'Someone you follow posted a new story.', [], '/home', 9],
        ['story_reaction', 'engagement', 'campaign', 'promotional', 'Story reaction', 'Someone reacted to your story.', [], '/notifications', 10],
        ['new_message', 'engagement', 'automatic', 'transactional', 'New message', 'You have a new message.', [], '/chats', 11],
        ['missed_call', 'calling', 'automatic', 'transactional', 'Missed call', 'You missed a call. Someone wants to connect.', [], '/calls', 12],
        ['incoming_call', 'calling', 'automatic', 'transactional', 'Incoming call', 'Someone wants to video call you.', [], '/calls', 13],
        ['online_host', 'calling', 'campaign', 'promotional', 'Your favourite is online', 'Your favourite person is online.', [], '/home', 14],
        ['low_coins', 'calling', 'campaign', 'promotional', 'Low coins', 'Your balance is running low. Recharge now.', [], '/wallet', 15],
        ['call_ended', 'calling', 'campaign', 'promotional', 'Call ended', 'Your call ended because your coins ran out.', [], '/wallet', 16],
        ['first_purchase_offer', 'coins', 'campaign', 'promotional', 'First recharge offer', 'Special bonus on your first recharge.', [], '/wallet', 17],
        ['special_discount', 'coins', 'campaign', 'promotional', 'Special discount', 'Exclusive limited-time discount.', [], '/wallet', 18],
        ['bonus_coins', 'coins', 'campaign', 'promotional', 'Bonus coins', 'Recharge and receive extra bonus coins.', [], '/wallet', 19],
        ['offer_expiring', 'coins', 'campaign', 'promotional', 'Offer expiring soon', 'Your exclusive offer expires soon.', [], '/wallet', 20],
        ['purchase_success', 'coins', 'automatic', 'transactional', 'Purchase successful', '{coins} coins successfully added to your wallet.', ['coins'], '/wallet', 21],
        ['abandoned_purchase', 'coins', 'campaign', 'promotional', 'Complete your recharge', 'Complete your pending recharge.', [], '/wallet', 22],
        ['new_earnings', 'host', 'campaign', 'promotional', 'New earnings', 'You earned coins from your latest call.', [], '/earnings', 23],
        ['new_call_opportunity', 'host', 'campaign', 'promotional', 'New call opportunity', 'Someone is looking for a video call.', [], '/home', 24],
        ['go_online_reminder', 'host', 'campaign', 'promotional', 'Go online', 'Turn on your online status to receive calls.', [], '/home', 25],
        ['new_interest', 'host', 'campaign', 'promotional', 'New interest', 'Someone is interested in connecting with you.', [], '/notifications', 26],
        ['withdrawal_update', 'host', 'automatic', 'transactional', 'Withdrawal update', 'Your withdrawal of {amount} is now {status}.', ['amount', 'status'], '/earnings', 27],
        ['earning_milestone', 'host', 'campaign', 'promotional', 'Earning milestone', 'Congratulations on reaching an earning milestone.', [], '/earnings', 28],
        ['welcome', 'retention', 'campaign', 'promotional', 'Welcome to LUVZY', 'Welcome to LUVZY!', ['name'], '/home', 29],
        ['inactive_user', 'retention', 'campaign', 'promotional', 'We miss you', 'We miss you. Come back and connect.', [], '/home', 30],
        ['daily_reminder', 'retention', 'campaign', 'promotional', 'Someone is waiting', 'Someone interesting might be waiting for you.', [], '/home', 31],
        ['weekend_special', 'retention', 'campaign', 'promotional', 'Weekend special', 'Connect with someone new this weekend.', [], '/home', 32],
        ['comeback_offer', 'retention', 'campaign', 'promotional', 'A special offer for you', 'A special offer is waiting for you.', [], '/wallet', 33],
        ['favourite_person_online', 'retention', 'campaign', 'promotional', 'Your favourite is online', 'Someone you recently connected with is online.', [], '/home', 34],
        ['account_verification', 'system', 'automatic', 'transactional', 'Verification update', 'Your verification status is now {status}.', ['status'], '/home', 35],
        ['account_warning', 'system', 'campaign', 'transactional', 'Account notice', 'Important account-related update.', [], '/settings', 36],
        ['account_deactivated', 'system', 'campaign', 'transactional', 'Account deactivated', 'Your account was deactivated. Contact support for help.', [], '/settings', 37],
        ['new_feature', 'system', 'campaign', 'promotional', 'New on LUVZY', 'Discover the latest LUVZY features.', [], '/home', 38],
        ['maintenance', 'system', 'campaign', 'promotional', 'Scheduled maintenance', 'LUVZY will be briefly unavailable for scheduled maintenance.', [], '/home', 39],
        ['terms_update', 'system', 'campaign', 'transactional', 'Terms and Privacy update', 'Our Terms and Privacy Policy were updated.', [], '/settings', 40],
        ['host_offline_alert', 'host', 'automatic', 'transactional', 'You are offline', 'You are offline, so you will not receive calls. Open LUVZY and go online to get calls.', [], '/home', 41],
        ['host_online_broadcast', 'calling', 'automatic', 'promotional', '{name} is online', '{name} is online now. Tap to say hello.', ['name'], '/home', 42],
        ['referral_reward_pending', 'coins', 'automatic', 'transactional', 'Referral reward under review', '{friend} reached the goal. Your {coins} bonus coins are under review.', ['friend', 'coins'], '/referrals', 43],
        ['referral_reward_approved', 'coins', 'automatic', 'transactional', 'Referral reward added', '{coins} bonus coins for inviting {friend} were added to your wallet.', ['coins', 'friend'], '/referrals', 44],
        ['referral_reward_rejected', 'coins', 'automatic', 'transactional', 'Referral reward not approved', 'Your referral reward for {friend} was not approved. Contact support if you have questions.', ['friend'], '/referrals', 45],
        ['host_auto_offline', 'host', 'automatic', 'transactional', "You're offline", "You missed {calls} in a row, so we set you offline. Go online when you're ready to take calls.", ['calls'], '/home', 46],
    ];

    /**
     * @return list<array{key: string, category: string, kind: string, purpose: string, title: string, message: string, placeholders: list<string>, deep_link: string, sort_order: int}>
     */
    public static function all(): array
    {
        return array_map(static fn (array $row): array => [
            'key' => $row[0],
            'category' => $row[1],
            'kind' => $row[2],
            'purpose' => $row[3],
            'title' => $row[4],
            'message' => $row[5],
            'placeholders' => $row[6],
            'deep_link' => $row[7],
            'sort_order' => $row[8],
        ], self::ROWS);
    }

    /** @return array{key: string, category: string, kind: string, purpose: string, title: string, message: string, placeholders: list<string>, deep_link: string, sort_order: int}|null */
    public static function find(string $key): ?array
    {
        foreach (self::all() as $entry) {
            if ($entry['key'] === $key) {
                return $entry;
            }
        }

        return null;
    }
}
