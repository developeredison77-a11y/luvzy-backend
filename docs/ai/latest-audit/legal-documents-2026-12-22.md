# Legal documents review, 2026-12-22

Scope: live LUVZY legal and help text, checked against the code. This report lists what changed, the facts confirmed in code (file:line), the host-terms version bump, the test runs, the OWNER INFORMATION REQUIRED list, and what is blocked.

No company name, registration, address, email, phone number, grievance officer, DPO or procedure was invented. Every such item is a bracketed placeholder and is listed below.

## Host terms version

- `config/legal.php:13` version `2026-11-24` -> `2026-12-22`.
- `config/legal.php:14` sha256 `590e757a...e12366` -> `50f673bf5bed94ecd1bfe316da487c945d955dcefb11ed93d4636ed8cc7682c3`.
- Hash method (verified in `app/Services/Legal/LegalDocumentService.php`, `currentEnglishHostTermsHash()`, and `tests/Feature/HostTermsAcceptanceTest.php:497-510`): sha256 of `json_encode(section, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS)` for the section with `id: host-terms`. Confirmed by reproducing the old hash `590e757a...` from the old fixture. The new hash was computed the same way with a one-off script outside the repo.
- Effect: the host-terms section text changed, so every host must accept again (`HostTermsService::hasAcceptedCurrent`). This is the intended mechanism.
- Consequence: any later edit to the host-terms section text (inside `resources/documents/terms-of-service.json`, `id: host-terms` and its subsections, including the `note`) changes the hash. Recompute and bump again.

## Files changed

| File | Change |
|---|---|
| `luvzy-backend/resources/documents/terms-of-service.json` | Rewritten. Host terms version 2026-12-22; first-pack wording corrected; withdrawal, hold, refund, account-closing and call-recording text corrected; new `referral-policy` section; "before publishing" notes removed; placeholders kept as owner items. |
| `luvzy-backend/resources/documents/privacy-policy.json` | Rewritten. Fraud-prevention and held-earnings section added; data table corrected (no email at sign-up, Agora, FCM, Razorpay, payout encryption and masking); retention table uses enforced schedules; deletion text corrected (suspension, not erasure); SDK list named; dating wording removed; review notes removed. |
| `luvzy-backend/resources/documents/community-guidelines.json` | "before launch" callouts replaced with verified statements or owner placeholders; `status` draft key removed; "dating" wording removed. |
| `luvzy-backend/resources/documents/faq.json` | faq-19, faq-20, faq-22 (calls, no recording), faq-27 (refunds and holds) corrected. |
| `luvzy-backend/lang/en/help.php` | `legal_page` draft and "before publishing" copy updated; `terms_lead` and FAQ "dating" wording removed; Razorpay "test mode" claim removed. |
| `luvzy-backend/config/legal.php` | Host terms version and sha256 (see above). |
| `luvzy-backend/tests/Fixtures/legal/terms-of-service.original.json` | Re-written from the new terms JSON, with literal `hostTermsVersion` and `hostTermsSha256` (the test compares sections and top-level values). Formatting is pretty-printed. |
| `luvzy-backend/tests/Feature/HostTermsAcceptanceTest.php` | `VERSION` constant `2026-11-24` -> `2026-12-22`. |
| `luvzy-backend/tests/Feature/HostTermsExposureTest.php` | `VERSION` constant -> `2026-12-22`. |
| `luvzy-backend/tests/Feature/HostTermsLockCoverageTest.php` | `VERSION` constant -> `2026-12-22`. |
| `luvzy-backend/tests/Feature/AdminUsersRealtimeTest.php` | `HOST_TERMS_VERSION` constant -> `2026-12-22`. |
| `luvzy-backend/tests/Feature/MemberRealtimeHintGapsTest.php` | `HOST_TERMS_VERSION` constant -> `2026-12-22`. |
| `luvzy-backend/docs/ai/latest-audit/legal-documents-2026-12-22.md` | This report. |

Not changed: `luvzy-backend/lang/en/legal.php` (no consumer; see Blocked). The website and app text were aligned later in the round (see Blocked, "Resolved later").

## Facts verified (file:line)

Eligibility and sign-up
- 18+ birth-date rule: `app/Http/Requests/Api/Concerns/ValidatesAdultBirthDate.php` (bounds: 18 years minimum, 111 years exclusive maximum). Used by `app/Http/Requests/Api/App/Auth/RegisterCustomerRequest.php:33` and `app/Http/Requests/Api/Website/Auth/RegisterCustomerRequest.php:43`. Date of birth is required.
- Sign-up fields: phone (OTP challenge), name, city, `account_type` boy|girl, date of birth, optional `referral_code` (`RegisterCustomerRequest.php:26-36`). No email field, so none is collected at sign-up.
- Phone OTP sign-in: `routes/api.php` (`/otp/request`, `/otp/verify`).

Boys, hosts, coins, chat and calls
- Chat pack of 20 messages; member messages 1-19 uncharged; pack price debited when the 20th message is sent; send rejected if balance short: `app/Services/ChatMessagingService.php:158`, `:269-278`, `:551-566` (`openPack`), `:572-576` (`payPack`).
- Plan seeds (defaults): Friendly 10 chat / 20 audio / 40 video, commission 30.00, lifetime withdrawal 0; Standard 15/30/60, lifetime 2,000,000 paise (Rs 20,000); Premium 20/40/80, lifetime 5,000,000 paise (Rs 50,000): `database/seeders/HostCallPlanSeeder.php:15-17`. Enforcement: `app/Services/HostPlans/HostPlanEligibility.php:34-45`, `HostPlanEligibilityEnforcer.php`, schedule `routes/console.php:40` (daily).
- Plan change interval default 7 days: `app/Services/HostCallPlanSelectionService.php:117`.
- Host set offline after 3 missed calls: `config/agora.php:34` (default 3), `app/Services/Calls/MissedCallPresenceGuard.php:47`.
- Call billing per started minute, first minute paid before join, prepaid unused minute refunded, end on insufficient balance: `app/Services/Calls/CallService.php:532`; `app/Services/Calls/CallBillingService.php:23-28`, `:73`.
- Gift cap 50 per call: `config/call_gifts.php:14`; `app/Services/Calls/GiftCallLimitService.php:15`, `:24` (admin-overridable setting). Not written into the Terms (not in the required list).
- Coin value default Rs 0.20: `app/Services/Wallet/RevenueShareCalculator.php:27`, `:55` (admin setting `coin.inr_per_coin`). Share = commission %, rounded half-up to the paisa (`RevenueShareCalculator.php:19`).
- Photo review on by default: `database/migrations/2026_11_17_000004_add_manual_media_review_setting.php:14`.
- Default city Kochi, device location not collected: `app/Models/UserProfile.php:18`. No location access found in code.
- Call recording: no recording start or acquire code found in `app/` or `config/` (search for record/cloud recording returned none).

Earnings and withdrawals
- Minimum withdrawal Rs 500 is the seeded default `finance.minimum_settlement_minor` = 50000 paise: `database/seeders/CoinRevenueSettingsSeeder.php:18`; read in `app/Services/HostWithdrawalService.php:262-265`; admin-changeable (`app/Http/Controllers/Admin/CoinRevenueController.php:83`, `:135`).
- Eligibility checks: verified host, minimum balance, payout account, account verification `verified`, earnings wallet, `earnings_held_at` null: `app/Services/HostWithdrawalService.php` `eligibility()` (around lines 36-50).
- Create request: amount must be at least the minimum (`HostWithdrawalService.php` `create()`, around lines 96-100); payout account must be verified (around line 112).
- Suggested payout date = request + 7 days, informational: `HostWithdrawalService.php` `create()` (`suggested_payout_at`); `config/earnings.php:5` (`hold_days` default 7); `app/Services/Wallet/EarningsMaturationService.php:20-30`. The code comment says it never blocks or expires a request.
- Host cancels own pending request and reserved amount is released: `HostWithdrawalService.php` `cancel()` and `releaseReservation()`.
- Admin message to host on rejection or failure: `app/Services/Admin/WithdrawalReviewService.php`, `app/Http/Requests/Admin/UpdateWithdrawalStatusRequest.php` (`host_message`).
- Payout bank details encrypted (casts) and shown masked (`account_number_last4`): `app/Models/HostPayoutAccount.php:15`, `:18-24`.
- No withdrawal fee found in code (search for withdrawal fee returned nothing). Owner to confirm.
- Earnings hold on refund or chargeback: `app/Services/Wallet/EarningsHoldService.php` docblock (lines 9-15): hosts paid with the buyer's coins are held; spending paused on chargeback.
- Current code vs coordinator's new rule: see Risks.

Referral policy
- Boys only, both referrer and referred: `app/Services/Referrals/ReferralAttributionService.php:27`, `:42`, `:51-52`.
- Code entered at sign-up, optional: `RegisterCustomerRequest.php:36` (both apps).
- Defaults: threshold 50000 paise (Rs 500), reward 500 coins, monthly cap 20, lifetime cap null, hold on strong risk: `database/migrations/2026_12_20_100001_create_referral_tables.php:17-18`, `:29-33`.
- One reward per referred member (unique referral): `app/Services/Referrals/ReferralRewardService.php` docblock (lines 20-30).
- Qualifying amount excludes refunds, lost disputes and reserved amounts: `app/Services/Referrals/ReferralQualification.php:40-70`.
- Holds: program paused, referrer inactive, account type changed, monthly or lifetime cap, strong risk: `ReferralRewardService.php:235-271`.
- Reversal limited to referrer's balance: `ReferralRewardService.php:300-302` and docblock.
- Keyed signal values: `config/referrals.php` (`signal_key`, HMAC).

Account closing and deletion
- In app: `POST /account/deletion`: `routes/api/member.php:76`; `app/Http/Controllers/Api/AccountController.php:22-27`. Profile label "Delete account" (`app/Services/...` in app: `luvzy-app/lib/core/text/app_text.dart` safetyDeleteAccount strings).
- Website signed out, SMS code: `routes/api.php:20-23` (`/website/account/deletion/otp`, `/confirm`); website page `/delete-account` at `luvzy-website/src/app/App.tsx:465`, `:476`; `luvzy-website/src/app/DeleteAccountPage.tsx:11-12`.
- Closing = status `suspended`, no row deletion; blocked during an active call or pending withdrawal; admin can restore: `app/Services/Account/AccountDeletionService.php:23-27` (docblock), `:44-66`.

Retention schedules (enforced)
- Notifications pruned after 15 days: `routes/console.php:24`.
- Presence history pruned after 90 days: `routes/console.php:38`.
- Expired website stories permanently removed hourly: `routes/console.php:19`; `app/Console/Commands/PruneExpiredWebsiteStories.php:27-28`.
- Story lifetime: `StorySetting.expiration_days` default 1: `database/migrations/2026_11_17_000002_extend_stories_for_approval_and_interactions.php:41`, `:52`; `app/Services/Admin/StoryModerationService.php:172`.
- Sanctum tokens pruned daily (24 h): `routes/console.php:13`. OTP challenges pruned daily: `routes/console.php:18`.
- No retention configured for: fraud signals, payout fingerprints, agreement records, financial ledger, safety reports (owner items).

Data and SDKs
- Device push tokens: `database/migrations/2026_12_10_000001_create_push_devices_table.php:13-18` (one row per app install, tied to the sign-in token). FCM client `app/Services/Push/FcmClient.php`.
- IP address columns: `database/migrations/0001_01_01_000000_create_users_table.php:33`; agreement acceptance IP `database/migrations/2026_11_24_000001_create_user_agreement_acceptances_table.php:27`.
- Fraud signals (HMAC, raw value not stored): `app/Models/UserRiskSignal.php:10`, `:28`; `app/Services/Referrals/UserRiskSignalRecorder.php:23-36` (record), `:57-64` (fingerprint, `hash_hmac`).
- Agora (calls): `config/agora.php:8`; `app/Services/Calls/AgoraTokenService.php`.
- Razorpay: `config/services.php:58-63`. The "sideload test checkout" gate is test-only (`app/Services/Payments/RazorpayClient.php:131-143`); no code fixes the live mode. Test-mode claim removed from copy.
- Legal documents served: `app/Http/Controllers/Api/DocumentController.php:13-22`; rendered by `app/Services/Legal/LegalDocumentService.php`.

## Owner information required

Each item is a bracketed placeholder or a claim the code does not settle. None were invented.

1. Operator legal name (individual or entity) and registered address and country. Terms `agreement` section; Privacy `who-we-are`, `meta`, `contact`.
2. Support email and postal address. Terms `contact`.
3. Privacy contact email, privacy or grievance contact name or role, grievance officer details and response timeline. Terms `contact`; Privacy `contact`.
4. Governing law and jurisdiction; dispute contact; complaint, mediation, arbitration or court process. Terms `governing-law`.
5. Liability cap or excluded-loss wording, if any, after legal review. Terms `disclaimers`.
6. Intellectual-property and copyright notice contact and process. Terms `intellectual-property`.
7. Coin expiry rule, if any. Terms `coins`.
8. Tax treatment of host earnings (TDS, GST, host status), and confirmation that no withdrawal fee applies. Terms `host-earnings`.
9. Payout KYC and bank-verification wording, and confirmation that withdrawal requests do not expire. Terms `earnings-withdrawals`, `host-earnings`.
10. Live values: Coin value (default Rs 0.20), Host share (default 30%), minimum withdrawal (default Rs 500), plan prices and plan lifetime thresholds (default Rs 20,000 Standard, Rs 50,000 Premium), plan change interval (default 7 days). Terms tables and text.
11. Referral caps: monthly 20 and no lifetime cap are defaults. Confirm. Terms `referral-policy`.
12. Retention periods: Coin ledger, purchases and payouts; safety reports and support requests; agreement acceptance records; call history; fraud signals and payout fingerprints (no retention is configured in code); whether personal data is erased or de-identified after closing, and after what period. Privacy `retention`, `deletion`, `fraud-prevention`.
13. Child-safety point of contact, CSAM response process and legal reporting procedure. Community Guidelines `child-safety` callout.
14. Appeal route, response timeline and safety contact. Community Guidelines `appeals`, `updates-and-contact`; Terms `reports-blocking`.
15. Server locations and cross-border transfer safeguards. Privacy `transfers`.
16. Whether any analytics or advertising tools are used and their consent options. Privacy `cookies`.
17. Confirm Razorpay live mode and live key are configured (copy no longer says test mode).
18. Confirm no call recording is enabled by any provider (Agora cloud recording not found in code).
19. Confirm LUVZY stores no full card numbers (Privacy `information-we-collect`).
20. Confirm whether the sign-up IP is stored raw or only as an HMAC (the coordinator described an HMAC; `users.ip_address` stores raw IP at the users table), and its retention.
21. Confirm story lifetime of 1 day (`expiration_days` default).
22. Confirm no email login or email collection exists beyond what the registration code shows.

## Blocked

**Resolved later in the same round (by the lead):**
- `luvzy-website/src/text/generated/en.json`: the 10 `help.legal_page.*` keys were synced by hand from `lang/en/help.php` (the generator `scripts/i18n/sync-fallback.mjs` does not exist; the file is hand-maintained). The hard-coded draft banners in `src/app/TermsOfServicePage.tsx`, `PrivacyPolicyPage.tsx` and `CommunityGuidelinesPage.tsx` now use those values ("Draft review:" became "Last updated:", "Before publishing:" became "Note:"). Website tests `tests/hostTerms.test.tsx` and `tests/hostTermsA11y.test.tsx` use version `2026-12-22`.
- `luvzy-app/lib/core/text/app_text.dart`: `authPendingDeleteMessage` is now "Close your account and hide your profile from other members." (member lists show only `status = active` accounts). `lib/modules/legal/document/presentation/widgets/legal_placeholders.dart` `hostTermsVersion` is `2026-12-22`.
- Held-earnings wording: the Terms host section and the Privacy Policy now say that a refunded, reversed or charged-back payment may pause the paid hosts' withdrawals during review (this matches `earnings_held_at`), and that only reward-traceable earnings are held when a referral reward is reversed (this matches `referral_earning_holds`). The host-terms hash was recomputed (value above).

**Still open:**
- `luvzy-backend/lang/en/legal.php` (67 KB) has no consumer. Nothing in `app/`, `routes/`, `resources/views/` or `tests/` calls `__('legal.…')`, and the four JSON documents are the served copies (`LegalDocumentService`). It still holds the old text ("before launch", dating wording). Not edited. Recommend deleting it, or keeping it in sync through a generator, as an owner decision.

## Risks and unverified items

- Held earnings: resolved, see "Resolved later" above. The wording matches the shipped code paths (`earnings_held_at` for payment reversals; `referral_earning_holds` for referral reversals).
- Fraud signals: verified after the backend change. `UserRiskSignalRecorder` records device and sign-up network signals for all account types (`PushDeviceController`, `CustomerRegistrationService`), and payout account and withdrawal snapshot fingerprints are written (`HostEarningsController::savePayoutAccount`, `HostWithdrawalService::create`).
- The old chat claim "first pack free, earns no host share" is not what the code does. Every pack is paid on completion. The text was corrected to match code. Confirm that this is the intended product rule.
- `earnings_held_at` and the admin review of earnings sources are described from code paths I read, not from running them.
- Website: `tests/hostTerms.test.tsx` and `hostTermsA11y.test.tsx` were updated to `2026-12-22`; the website legal and help tests were run by the lead (results in `release-blockers-2026-12-22.md`).
- The fixture `tests/Fixtures/legal/terms-of-service.original.json` was regenerated from the new JSON. Its name says "original"; the test requires it to match the live sections. Owner may prefer a different fixture policy.
- `json_encode` drift: the hash was computed with PHP 8.5 `json_encode`. The old hash reproduced with the same method, so the method is consistent.

## Test runs (backend, one file at a time, `-d memory_limit=1G`)

Command form: `C:/Users/user/.config/herd/bin/php85/php.exe -d memory_limit=1G vendor/bin/phpunit tests/Feature/<File>.php`

- `HostTermsAcceptanceTest`: OK (33 tests, 227 assertions).
- `HostTermsExposureTest`: OK (12 tests, 161 assertions).
- `HostTermsLockCoverageTest`: OK (8 tests, 40 assertions).
- `AdminUsersRealtimeTest`: OK (31 tests, 282 assertions).
- `MemberRealtimeHintGapsTest`: OK (15 tests, 57 assertions).

JSON validity: all four documents and the fixture parse with `json_decode(..., JSON_THROW_ON_ERROR)`.

Not run: the full suites, `flutter test`, and the website vitest suites.
