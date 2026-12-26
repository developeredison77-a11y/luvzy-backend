# Referral qualification and payment sources (audit, 2026-12-22)

> **Decision (2026-12-23): Play purchases count — implemented.** Verified Google Play purchases (`provider = google_play`, INR only) now count toward the ₹500 referral qualification using `amount_minor - refunded_minor`. Refunds and voids reverse the reward exactly as for Razorpay. Play purchases with `mode = test` never count in production. Sections 1 and 2 below describe the state before this change. Code: `ReferralQualification::compute()`. Tests: `tests/Feature/Referrals/ReferralGooglePlayQualificationTest.php`.

**PAYMENT OWNER DECISION REQUIRED.** This is an audit only. No payment, referral, coin-crediting, refund, GST or Razorpay code or setting was changed. Razorpay stays in test mode.

## 1. Which payment sources count today

`app/Services/Referrals/ReferralQualification.php::compute()` adds up the referred member's `coin_purchases` rows that match all of these:
- `provider = 'razorpay'`;
- status `paid`, `partially_refunded` or `refunded`, with `paid_at` and `provider_payment_id` set;
- not a sideload test order (`play_report_status != 'sideload_test'`);
- `mode` equal to the expected Razorpay mode: always `live` in production (`app()->isProduction()`), otherwise the configured Razorpay key's mode.

So these count: Razorpay purchases on the website, and Razorpay purchases inside the Android app (when the Android Razorpay path is enabled under Google Play User Choice Billing). These never count: demo orders, sideload test checkout orders, test-mode payments in production, and legacy rows without a mode.

## 2. Play Billing purchases

> **Update 2026-12-23 (uncommitted, not verified in Play Console):** Play Billing is now built. Verified Play purchases
> (`provider = google_play`, INR) count toward the threshold, and test-mode purchases never count in production. See
> `docs/google-play-billing.md` section 8. The text below describes the state on 2026-12-22.

Google Play Billing (Google's own checkout) was **not implemented** on 2026-12-22. There was no Play Billing provider, no purchase-token verification and no `coin_purchases` row with a Play provider. The `provider = 'razorpay'` filter then excluded any Play purchase.

Related code that exists but is not Play Billing: `app/Services/Payments/GooglePlay/ExternalTransactionReporter.php` reports Android Razorpay purchases to Google Play as external transactions (User Choice Billing). It is dormant until `services.google_play.alternative_billing_enrolled`, the package name and a service account are configured. Its reporting status does not affect referral qualification.

## 3. How the total is calculated

- **Amount per purchase:** `coin_purchases.amount_minor`, set from the pack's `price_minor` when the order is created (`CoinPurchaseService.php:887`). This is the price the member pays (paise).
- **GST:** no tax is added or removed in qualification. The pack price is what the member pays. The admin setting `sale_tax_basis` (inclusive or exclusive) and the tax rate are used only by admin revenue reporting (`app/Services/Admin/RevenueCalculationService.php:66-70`), not by checkout or referral qualification. So the ₹500 threshold is compared with the amount actually paid, which includes any GST contained in the pack price.
- **Per purchase contribution:** `net = amount_minor − refunded_minor`, minus any pending admin refund still awaiting Razorpay (`reservedByPurchase`).
- **Disputes:** a purchase with a lost dispute contributes nothing. A purchase with an open dispute (or `closed` awaiting outcome) contributes nothing for now and marks the referral as pending. A won dispute counts normally.
- **Cumulative:** contributions are summed over all qualifying purchases of the referred member (no time window). The reward is created when `qualifyingMinor >= referral_settings.threshold_minor` (`ReferralRewardService.php:135`). `threshold_minor` defaults to 50000 (₹500) (`app/Models/ReferralSetting.php:40`) and is not editable in the admin UI.

## 4. What each owner decision would require

| Decision | Code changes | Policy and document changes |
|---|---|---|
| A. Keep Play Billing purchases excluded (today's behaviour) | None. If Play Billing is added later, keep the `provider = 'razorpay'` filter. | State in the Terms Referral Policy and the FAQ which purchases count (for example "coin purchases paid through our card/UPI checkout"), so members are not misled when Play Billing exists. |
| B. Count Play Billing purchases | Build Play Billing first: a provider value, server-side purchase verification (androidpublisher purchases API), idempotent coin crediting, and refund/chargeback handling through the Voided Purchases API that feeds the existing refund, dispute and referral reversal paths. Then add the Play provider to `ReferralQualification` with the same refund and dispute rules, and decide the amount basis (price paid by the member, or net after Google's fee). Add a mode equivalent (license testers must never count in production). Regression tests for each path. | Update the Referral Policy and FAQ. Data safety and the privacy policy must cover Play purchase data. Check Google Play payments policy for rewards tied to Play purchases. |
| C. Count only the amount excluding GST | Store the tax portion per purchase at order time (or compute it from a fixed rate and basis) and subtract it in `ReferralQualification`. Decide whether to raise or keep the ₹500 figure. Tests for both bases. | Referral Policy must say "₹500 excluding GST" (or the new rule). Existing referrals evaluated under the current rule need a stated transition rule (no retroactive change to rewards already credited). |
| D. Change the ₹500 threshold | Update the single `referral_settings` row through a reviewed, audited operation (it is not editable in the admin UI by design). No code change. | Update the Referral Policy, FAQ and any in-app copy that shows ₹500. |

Nothing above was implemented.

## Decision (2026-12-23): Play-qualified referral reward hold — implemented

Owner rule: when a referrer already has 3 or more Play-qualified referred friends, every further Play-qualified referral reward carries the extra reason `play_qualified_limit`. (Since 2026-12-23 every reward waits in `pending_review` until an admin approves or rejects it; see the note below.) The friend's Play purchase is never blocked or delayed, and a reward is never credited automatically.

- **Play-qualified:** the friend's Google Play contribution was needed to reach the threshold: `playQualifyingMinor > 0` and the non-Play part of `qualifyingMinor` is below `threshold_minor`. A friend who reached ₹500 with Razorpay alone is not Play-qualified. Stored once, at reward creation, in `referral_rewards.play_qualified`.
- **Limit:** `config('referrals.play_qualified_review_after')`, default 3, no admin UI. The count covers every earlier Play-qualified reward of the referrer in any status, so credited, held, voided and reversed rewards all count (monotonic). `0` holds every Play-qualified reward.
- **Hold reason:** `play_qualified_limit`, listed next to any other reason (monthly cap, risk). The count runs under the referrer's code-row lock, so two friends qualifying together cannot both pass the limit.
- **Admin:** approve credits once (ledger key `referral-reward:{id}`), void is final, both audited as before. The list has a "Google Play" badge and filter; the detail shows "Qualified with Google Play" and the earlier-friend count on the held event. The member app shows `pending_review` as under review as before.
- **Superseded in part (2026-12-23, owner): every reward now waits for admin approval.** The 3-friend Play limit above only adds the reason `play_qualified_limit` after `admin_approval_required`; it no longer decides whether a reward waits. Details in `docs/ai/decisions.md` (2026-12-23, referral approval).
- **Admin copy fix:** the payments section and the exclusion reasons now name Razorpay and Google Play (INR) as counting providers.
- **Unchanged:** OTP, shared-device checks, qualification rules, Razorpay referral behaviour, existing coin transactions and ledger rows.
- **Code and tests:** `ReferralRewardService::createReward()` and `holdReasons()`, `ReferralQualification::compute()`, migration `2026_12_23_000002_add_play_qualified_to_referral_rewards.php`. Tests: `tests/Feature/Referrals/ReferralPlayQualifiedHoldTest.php`, `FinancialMySqlReferralRaceTest` (race case, needs the MySQL harness).
