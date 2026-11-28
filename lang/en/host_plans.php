<?php

return [
    'card' => [
        'aria' => ':name plan',
        'aria_current' => ':name plan, your current plan',
        'badge_default' => 'Default',
        'badge_plan' => 'Plan',
    ],
    'confirm' => [
        'switch_to' => 'Switch to :name',
        'switching' => 'Switching…',
        'text' => [
            'one' => 'Members will pay :chat_coins coins per :chat_messages messages, :audio_coins coins per audio minute and :video_coins coins per video minute. After switching, your next plan change is possible on :date (:count day).',
            'other' => 'Members will pay :chat_coins coins per :chat_messages messages, :audio_coins coins per audio minute and :video_coins coins per video minute. After switching, your next plan change is possible on :date (:count days).',
        ],
        'title' => 'Switch to :name?',
    ],
    'error' => [
        'change_failed' => 'Your plan could not be changed. Please try again.',
        'load_failed' => 'Host plans could not be loaded.',
    ],
    'inactive' => [
        'text' => 'Your account is not set up to earn from chats and calls yet. The LUVZY team turns this on; please contact us if you think this is a mistake.',
        'title' => 'Earning is not active on your account',
    ],
    'notice' => [
        'switched' => 'You are now on the :plan plan.',
        'switched_with_date' => 'You are now on the :plan plan. You can change your plan again on :date.',
    ],
    'page' => [
        'eyebrow' => 'YOUR EARNINGS',
        'info' => 'Members pay in coins at your plan\'s rates. Your share is added to Earnings as ₹ after every chat pack and call minute; withdraw it from the Earnings page.',
        'subtitle_percent' => 'Choose what members pay to chat and call with you. You earn :percent of every chat pack and call minute.',
        'subtitle_share' => 'Choose what members pay to chat and call with you. You earn your share of every chat pack and call minute.',
        'title' => 'Host Plans',
    ],
    'plan' => [
        'can_change' => [
            'one' => 'You can change your plan now. After a change, the next one is possible after :count day.',
            'other' => 'You can change your plan now. After a change, the next one is possible after :count days.',
        ],
        'choose' => 'Choose :name',
        'current' => 'Current plan',
        'default_lower' => 'default',
        'loading' => 'Loading your plan…',
        'loading_aria' => 'Loading host plans',
        'locked_note' => 'Your next plan change is possible on :date. Need it sooner? :contact.',
        'none' => 'No plan',
        'none_available' => 'No host plans are available right now.',
        'see_earnings' => 'See your earnings',
        'switch_on' => 'You can switch on :date.',
        'your_plan' => 'Your plan',
    ],
    'rate' => [
        'chat' => 'Chat',
        'chat_value' => ':coins coins / :messages messages',
        'coins_per_min' => ':coins coins / min',
        'you_earn' => 'You earn :amount',
        'you_earn_per_min' => 'You earn :amount / min',
    ],
    'toast' => [
        'selected' => [
            'message' => 'Your host plan has been saved.',
            'title' => 'Plan selected',
        ],
    ],
    'wait' => [
        'text' => 'Plans can be changed once per waiting period. If you need to change your plan sooner, send us a request and the LUVZY team will look at it.',
        'title' => 'You can switch plans on :date',
    ],
];
