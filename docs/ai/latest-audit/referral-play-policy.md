# Referral program: implementation review and Google Play policy implications

> **Update 2026-12-23 (owner):** every referral reward is now reviewed and approved by an admin before the 500 coins are credited; the rows below that say a reward is credited when the threshold is reached, or held only for caps and risk, describe the earlier behaviour. The member is told by inbox and push when a reward is under review, added or not approved, and the Terms Referral Policy now says so. See `docs/ai/decisions.md` (2026-12-23).

Prepared 2026-12-22. Docs only. No code was changed, no tests or builds were run, no secrets were read. Nothing here is submitted or approved. Payment and Play Billing: BLOCKED - OWNER RESERVED PAYMENT VERIFICATION (this review does not assess it; section 3 notes where the referral rules depend on it).

Labels: FACT = read in code or on a fetched page. INTERPRETATION = my reading, not policy text. Policy pages were fetched through WebFetch, which condenses text, so quotes are as extracted.

## 1. What the program does (FACT, from code)

| Topic | Behavior | Evidence |
|---|---|---|
| Who can refer | Boys (members) only. The referrer must be an active boy account. | `ReferralAttributionService.php:39-44`; app text `referralsBoysOnlyMessage` (`app_text.dart:3269-3271`); website route `BoyOnlyRoute` (`luvzy-website/src/app/App.tsx:501`) |
| Who can be referred | A new boy account, attached only at registration with the code. A referrer cannot refer himself. Existing accounts cannot be attached later. | `ReferralAttributionService.php:25-44`; `CustomerRegistrationService.php:63-104` |
| Code entry | Optional field "Referral code (optional)" at sign-up (`app_text.dart:3272`). Every rejection returns the same error, so a client cannot tell whether a code exists. A per-attempt limiter returns 429 after too many tries. | `ReferralAttributionService.php:24`; `CustomerRegistrationService.php:63-67` |
| Share link | `{base}/register?ref={code}`: a website sign-up link plus a QR code of it. Base is `REFERRAL_SHARE_BASE_URL`, else the first web origin, else `APP_URL`. It points to registration, not to a purchase page. | `config/referrals.php:9-14`; `referral_qr.dart`; `ReferralQrMatrix.php` |
| Reward trigger | The referred member's retained, qualifying payments reach `threshold_minor` = 50000 minor units (INR 500). One reward per referred member, ever (unique `referral_id`). | `2026_12_20_100001_create_referral_tables.php:17`, `:30`; `ReferralRewardService.php:24-31`, `:133-134` |
| Reward type | `reward_coins` = 500 coins, credited to the referrer's in-app coin wallet. Not cash, not a bank payout. Admin-editable settings row. | `create_referral_tables.php:18`, `:31`; `ReferralRewardService.php:203`, `:221`; app text "bonus coins" `app_text.dart:3229`, `:3233` |
| Coins vs cash | Terms: purchased coins are "not legal tender, a bank deposit, an investment or a stored-value payment account" and "cannot be redeemed or withdrawn as cash". Withdrawals are host earnings only. | `terms-of-service.json:95`, `:124-127`. Not verified: that bonus coins can never enter a withdrawable balance. Hosts cannot refer (boys only), which supports this. |
| Which payments count | Razorpay purchases only (`provider = razorpay`), status paid, partly refunded or refunded, mode `live` in production. Sideload test purchases are excluded. Lost disputes are excluded. | `ReferralQualification.php:30-39`, `:55-59`, `:79-86` |
| Anti-fraud | Hashed (HMAC) risk signals: shared device, shared UPI id, shared payer phone or email, payer contact equal to the referrer's phone, shared sign-up network, a cluster of 3 or more friends sharing a signal. Strong signals hold the reward for admin review. Weak signals only flag. | `ReferralRiskAssessor.php:12-81`; `config/referrals.php:17-23`; `ReferralRewardService.php:267-269` |
| Caps and holds | Monthly cap 20 rewards (default), optional lifetime cap, program pause switch, inactive referrer, account type changed. A held reward waits as `pending_review`. | `create_referral_tables.php:19-21`; `ReferralRewardService.php:235-271` |
| Reversal | If the friend's retained payments later fall below the threshold (refund or lost dispute), the reward is reversed and coins are debited from the referrer's wallet; a shortfall is recorded if the coins were already spent. | `ReferralRewardService.php:301-304`, `:336-372` |
| Reviewer visibility | In-app screen "Invite friends" (`referralsTitle`), with "How it works" text: "A friend signs up as a new member with your code. When your friend has spent {amount} on coins, you get {coins} bonus coins." | `app_text.dart:3227-3233`; `referral_how_it_works.dart` |
| Documentation of the program | Not in the Terms, Privacy Policy, FAQ or Community Guidelines. A grep for "referr" in `resources/documents` found nothing. | `luvzy-backend/resources/documents/*.json` |

Correction to the earlier brief: the reward is bonus coins, not cash.

## 2. Google Play policy references

| Topic | What the fetched page says (FACT) | URL |
|---|---|---|
| Incentivized actions (definition, 2017 blog) | "We deem an action to be incentivized if a user is offered money, goods, or the equivalent in exchange for the action - be it a rating, review or install." Google said it would not automatically remove apps for using incentivized installs as one channel, but would "monitor for, and take action against behaviour that compromises the integrity of the store", including filtering such installs and removing apps from top charts. Incentivized installs used solely to manipulate placement are a policy violation. This is a 2017 post and may predate current wording. | https://android-developers.googleblog.com/2017/06/google-plays-policy-on-incentivized.html |
| User ratings, reviews and installs (current help page) | Prohibits manipulating placement, including "inflating product ratings, reviews, or install counts by illegitimate means"; "incentivizing users to install other apps as the app's main functionality"; "Don't offer rewards or incentives for ratings or reviews"; example violation: "Asking users to rate your app while offering an incentive". The page does not mention referral programs. | https://support.google.com/googleplay/android-developer/answer/9898684 |
| Metadata | No deceptive claims, spammy keywords, unattributed testimonials or inappropriate content in the listing. Does not address incentives. | https://support.google.com/googleplay/android-developer/answer/9898842 |
| Real-money gambling, games and contests | Covers wagering for real-money prizes. Loyalty programs may reward users with "real world prizes or monetary equivalent" only when supplementary to a genuine, separate monetary transaction. It does not address referral rewards or rewards for installs. | https://support.google.com/googleplay/android-developer/answer/9877032 |
| Financial features declaration | The form has a category "Rewards, points, frequent flier miles, and other incentives" under purchase agreements. The page does not define it. | https://support.google.com/googleplay/android-developer/answer/13849271 |
| Financial Services policy | Does not address payouts or rewards to users. | https://support.google.com/googleplay/android-developer/answer/9876821 |
| Virtual currency | "In-app virtual currencies must only be used within the app ... for which they were purchased" (from the earlier matrix, answer/9858738). Bonus coins are not purchased. Payments are BLOCKED - OWNER RESERVED PAYMENT VERIFICATION. | https://support.google.com/googleplay/android-developer/answer/9858738 |
| Data safety | Declarations must cover collected data, including fraud-prevention data. | https://support.google.com/googleplay/android-developer/answer/10787469 |
| Deceptive behavior / misrepresentation | Cited in the earlier matrix (answer/9888077, answer/10065487): "false or misleading information or claims". Not re-fetched in this pass. | https://support.google.com/googleplay/android-developer/answer/9888077 |

Not found: a current Play policy page that names or bans referral rewards, cash referral rewards, or invite-a-friend programs. I searched and fetched the pages above; absence of text is not permission.

## 3. Interpretation (labelled as interpretation, not policy text)

1. Incentivized installs. The program pays a reward only after the referred member has bought INR 500 of coins, so it is not pay-per-install and not pay-per-sign-up. This is closer to the gambling page's loyalty rule (a reward supplementary to a genuine, separate monetary transaction) than to an "incentivized install". It is still an incentive offered for bringing in new users, and the 2017 definition ("money, goods, or the equivalent" for an install) could be read broadly by a reviewer. Risk: low to medium. The 2017 post says Google acts against manipulation of store integrity, not against referral channels as such.
2. Ratings and reviews. The program has no link to ratings or reviews (no code found tying rewards to ratings). Risk: none found. Keep it that way; never reward a rating or review.
3. Misleading incentives and deceptive behavior. The app text is specific and truthful: "bonus coins" after the friend has spent a stated amount (`app_text.dart:3233`), with statuses "Under review", "Not eligible" and "Reversed" shown to the user. The risk is omission: the Terms do not describe reversal, holds or caps. Risk: medium for consumer-law and deceptive-claims reasons, low for Play policy. Add the rules to the Terms.
4. Coin value. 500 coins are described as "bonus coins", not as INR. Do not describe the reward as cash, INR, money or earnings anywhere, including the listing, push messages and support text.
5. Store listing. No Play page I fetched requires or forbids mentioning referrals. The owner decision is to keep the program out of the store listing. That is consistent with the (2017) wording that a listing should not highlight install incentives (the ratings page search result said so; the page itself did not mention store listing incentives, so I did not rely on it). Not mentioning it in the listing is not concealment as long as reviewers are told (section 5).
6. Dependence on payments. The reward needs a live Razorpay purchase (`ReferralQualification.php:32`, `:37`). In the release build, Razorpay checkout is disabled and Play Billing is not yet integrated, so no member can qualify a referral in a Play release today. When the owner enables a billing path, `provider = razorpay` will not count Play Billing purchases unless the code is extended. BLOCKED - OWNER RESERVED PAYMENT VERIFICATION. Also note the in-app text "spent {amount} on coins" refers to buying coins; whether that is acceptable depends on the owner's billing decision.
7. Privacy. Risk signals (device, UPI id, payer contact and email, sign-up IP) are hashed with an HMAC key, but they are still personal data used for fraud prevention. The Privacy Policy does not mention them. Data safety must list device or other IDs, financial info and fraud prevention purposes for these.
8. Financial features declaration. A coin reward could be read as "Rewards, points ... and other incentives". Interpretation: this category is aimed at payment and purchase-agreement apps, not an in-app bonus. Owner decision; ask Play Support if certainty matters.
9. Minors. Referrals do not weaken the 18+ gate; the referred account must still pass the date-of-birth check at sign-up (`ValidatesAdultBirthDate.php`).

## 4. Recommendations

1. Add a Referral section to the Terms of Service: who can refer, the sign-up code, the INR 500 spend condition, 500 bonus coins, one reward per referred member, monthly cap, holds for review, reversal after refunds or lost disputes, no cash value, no transfer, right to withdraw the program. Mirror it in the FAQ.
2. Add referral risk signals to the Privacy Policy and to Data safety (device or other IDs; financial info for payer contact and UPI; purpose fraud prevention).
3. Keep rewards tied to a genuine purchase. Never reward installs, sign-ups alone, ratings or reviews.
4. Never use the words cash, earn money, income or INR for the referral reward. Keep "bonus coins".
5. Keep the referral program out of the store title, descriptions, screenshots and promo video. Do not hide it in the app, and tell reviewers (section 5).
6. Before enabling a Play billing path, decide how Play purchases count toward the threshold. Owner reserved.
7. Optional: ask Play Support in writing whether coin rewards for referred purchases are acceptable. Keep the answer with the submission records.
8. Verify, with the owner, that bonus coins can never become part of a withdrawable host balance. Not verified in this pass.
9. Keep `rewards_enabled` available as a kill switch in admin, so the program can be paused if Play objects (`create_referral_tables.php:16`; `HOLD_PROGRAM_PAUSED`).

## 5. Suggested reviewer-note wording (for the Console App access / notes field; the owner edits)

```
LUVZY is an app for adults aged 18 and over: profiles, chat, stories and live audio/video calls between members.

Referral program (member accounts only): members can share an invite code or link. A new member can enter the code at sign-up. After the invited member has bought coins worth INR 500, the inviter receives 500 bonus coins in the in-app wallet. Bonus coins are not cash and cannot be withdrawn. There is one reward per invited member, a monthly limit, and manual review or reversal if a purchase is refunded, disputed, or looks like self-referral. Rewards are never tied to ratings, reviews, or installs alone. Where to see it: sign in with the member test account, open the invite-friends screen from the profile or home area.

Reviewer accounts: [OWNER INFO REQUIRED: phone number and reusable access method, entered only in the Console form, not in this document].
```

Interpretation: telling the reviewer about the program, with the exact rule and where to find it, avoids a "concealed behavior" reading while the store listing stays focused on the core product.

## 6. Status

| Item | Status |
|---|---|
| Referral implementation (eligibility, anti-fraud, reversal, coins not cash, boys only, share link) | Reviewed by reading code; not tested |
| Play policy text on referral rewards | No dedicated page found; interpretation above |
| Terms and Privacy Policy cover the program | NOT DONE (RISK) |
| Store listing mention | None (owner decision) |
| Reviewer note | Draft above, owner to approve |
| Payment-dependent parts | BLOCKED - OWNER RESERVED PAYMENT VERIFICATION |
| Submitted or approved by Google | No |
