# Outstanding release blockers: completion report (2026-12-22)

Owner brief "LUVZY — Outstanding Release Blockers: Mandatory Completion", items 1 to 9. All work is uncommitted on `main` in the three repos (backend, app, website). Nothing was committed, pushed, deployed or published. Payment gateway code was not changed. Razorpay stays in test mode.

Detailed records:
- Referral holds design and round history: `referral-earning-holds-design.md`.
- Combined fraud review and protection status: `combined-fraud-review-2026-12-22.md`.
- Legal documents: `legal-documents-2026-12-22.md`.
- Play Console checklist: `play-console-submission-checklist.md`.
- Referral program and Play policy: `referral-play-policy.md`.

## How it was checked

This was level 3 work (money, permissions, migrations). Each fix round was implemented by a Claude implementer and verified by a separate tester (SQLite suites, MySQL race tests on a synthetic database, full suite, mutation checks), a code reviewer and a security reviewer. Five fix rounds ran: the first build, then rounds 3, 4 and 5 for the review findings (round 2 split the work into two parts). The non-Anthropic second-opinion review could not run: the free OpenCode models hit a usage limit or timed out on all three attempts.

## Test evidence (run in this session)

| Check | Result |
|---|---|
| Backend full SQLite suite (after round 4) | 3398 tests, 54556 assertions, 1 failure (AUD-023: Windows Defender removes the test's fake image file; known environment issue, not a product bug), 111 skipped (MySQL-gated tests, run separately below) |
| Backend full SQLite suite (after round 5) | see "Round 5 verification" below |
| Backend MySQL financial suite (synthetic DB `luvzy_financial_test_*`) | 110 tests, 0 failures; includes 13 referral hold race cases (R1 to R7) |
| New hold and fraud test files (SQLite) | ReferralEarningHoldTest 16, ReferralEarningHoldWithdrawalTest 7, ReferralEarningHoldRound3Test 9, ReferralEarningHoldRound4Test 9, AdminReferralEarningHoldPagesTest 5, AdminWithdrawalFraudProtectionsTest 24, AdminWithdrawalFraudRound3Test 14, AdminWithdrawalFraudRound4Test 14, AdminWithdrawalFraudRound5Test 8, tests/Feature/Fraud 32: all pass |
| Mutation checks | 21 deliberate code breaks across rounds 1 to 5 (before the final tester run), each caught by a test; files restored byte-identical (sha256) |
| Host terms / legal tests | HostTermsAcceptanceTest 33, HostTermsExposureTest 12, HostTermsLockCoverageTest 8, UntestedApiRoutesTest 24: pass |
| Admin TypeScript | `npx tsc --noEmit`: pass |
| Pint (changed PHP) | pass (one pre-existing style issue in `tests/Feature/QueryEfficiencyTest.php`, untouched) |
| Flutter full suite | 2788 passed, 18 skipped (screenshot tests that need a dart-define), 0 failed |
| `flutter analyze` | No issues found |
| Website full vitest | 676 of 677 passed; the one failure (`likedYou.test.tsx`, "Try again when loading more fails") passes alone (30/30), a load-timing flake |
| Website UI check (browser, 1280 and 390 wide) | /terms, /privacy-policy, /community-guidelines, /delete-account, /help render with no page overflow; draft banners gone; one leftover "dating" phrase found and fixed |

## A. COMPLETED AND VERIFIED

**1. Home hero text.** "YOUR VIDEO DATING COMMUNITY" was replaced with "A PRIVATE SPACE TO CONNECT" in the app (`lib/core/text/app_text.dart`), the website (`src/app/App.tsx`, `src/text/generated/en.json`) and the backend copy (`lang/en/home.php`), with their tests. No layout, style or theme change. Leftover "dating" wording was removed from the served legal and help text (the last one, "live dating interactions" in the community guidelines, was found by the browser check and fixed). Verified by the app home and journey tests, website home tests and a source search. The logged-in `/home` hero was not opened in a browser (it needs a member login); its CSS is unchanged.

**2. Referral reward fraud: earnings holds.** Every requirement of item 2 is implemented:
1. Reward-funded transactions are identified by walking the referrer's coin ledger after the reward credit (rule `own_coins_first_v1`: the referrer's own coins are treated as spent first).
2. Each coin debit is traced to the host earning it paid (call minute, gift, chat pack).
3. Holds are stored per reward, earning and host (`referral_earning_holds`).
4. Withdrawals cannot pay held earnings: the withdrawable amount excludes active holds, and approval is refused when it would pay held earnings. If a hold appears after approval, marking the request paid (the bank transfer has already happened by then) needs an audited acknowledgement checked against the exact current holds.
5. The admin withdrawal page lists the open referral cases, held amounts and sources.
6. Admins get the case link, source call or chat, coins spent, reward coins within them and the amounts.
7. Holds are released automatically when a dispute is won, the referrer covers the reward, or an authorized admin (needs `withdrawals.approve`) resolves the case.
8. Every hold and release writes a `referral_events` record (and a log line). Admin case resolves also write an admin audit entry with the released hold ids; automatic holds and releases have no admin actor.
9. A unique key prevents duplicate holds; releases update only active rows; one earning can never be held above its amount across rewards.
10. Only the traceable amount is held; the host's other earnings stay withdrawable.
No balance or ledger row is changed by the hold code. All writes use database transactions with a fixed lock order; MySQL race tests prove no deadlock or lost hold for the tested races. The host sees the held amount ("under review") in the app and website earnings pages.

**3. Combined fraud review.** Threat matrix and findings F1 to F11 are in `combined-fraud-review-2026-12-22.md`. Implemented without changing approved rules (instant request at ₹500 minimum, manual approval, no daily gift caps, 50 gifts per call):
- F1: funding-risk panel at approval (payer links, refunds, disputes, alerts, young accounts, recent purchases, referral coins), with an audited acknowledgement bound to the warnings the admin saw; realized-loss alert when a payment is reversed after payout. The window cannot be shortened by cancelling and re-requesting, refunded minutes or admin debits.
- F2: device and sign-up network signals for all account types; payer/host link flags.
- F3: payout account and bank fingerprints (keyed hash) on accounts and withdrawal snapshots; shared-account warning.
- F4: separation of duties: an admin who credited coins to a payer, released holds on the host or approved a reward whose referrer paid the host cannot approve that host's withdrawal for 90 days (audited single-approver exception).
- F5: payment alerts for pair volume, payer concentration (single and top two), new payers and earnings spikes, covering gifts, calls and chat packs. Alerts only, nothing blocked.
- F7: negative-margin guard on coin, pack and plan settings, with an audited confirmation.
- F8 to F11: fail-closed approval, snapshot mismatch confirmation, open disputes shown on release, cancel count shown.

**4. Legal documents.** Terms of Service (with a new Referral Policy section), Privacy Policy, Community Guidelines and FAQ were rewritten against the code. They state: boy coin purchases are non-refundable; minimum withdrawal ₹500; the 7-day wording is used only for the informational payout date; withdrawals can be paused when a payment is refunded or charged back; referral-traceable earnings are held during review; account closing hides the profile and keeps records; data collected, fraud signals and payout fingerprints. Draft notes and misleading text were removed. No company details, addresses, emails or procedures were invented: each missing fact is a bracketed `[OWNER INFORMATION REQUIRED: …]` placeholder. No legal certification or regulatory approval is claimed. Host terms version is now `2026-12-22` (new sha256 in `config/legal.php`), so every host must accept again. The website legal pages and the app use the same version and text.

**5. Play Console declarations (preparation only).** `play-console-submission-checklist.md` gives exact values and code evidence for category, audience and Restrict Minor Access, content rating, Data safety, privacy and deletion URLs, child safety standards, full-screen intent, foreground service types, every permission, financial features, app access, store listing drafts, assets and technical requirements. Nothing was submitted.

**6. Referral rewards and Play policy.** `referral-play-policy.md` describes the program from code, cites the Play policy pages, separates interpretation from policy text, and recommends keeping the program out of the store listing while telling reviewers about it (draft reviewer note included). The referral program is not hidden in the app.

**7. Documentation.** Audit documents above updated; files changed are listed below.

## B. BLOCKED ONLY BY GOOGLE PLAY DEVELOPER ACCOUNT ACCESS

- Create the app, set the package id, enroll in Play App Signing, upload the first AAB.
- Submit App content: privacy policy URL, app access with reviewer instructions, ads, content rating questionnaire, target audience, Data safety form, financial features declaration, Dating declaration and Restrict Minor Access, Child Safety Standards declaration, full-screen intent, foreground service types with demo videos.
- Trader status and contact details; store listing text and assets; closed testing if the account type requires it.
- Pre-launch report and the 16 KB page-size check on a real Play upload.

## C. OWNER INFORMATION REQUIRED

The 22 items in `legal-documents-2026-12-22.md` ("Owner information required"), in short:
- Operator legal name, registered address and country; support email and address.
- Privacy and grievance contact, grievance officer, response timeline.
- Child-safety point of contact and CSAM reporting procedure; appeal route and safety contact.
- Governing law, jurisdiction and dispute process; liability wording after legal review; IP notice contact.
- Coin expiry rule; tax treatment of host earnings; payout KYC wording.
- Confirmation of live values (coin value, host share, minimum withdrawal, plan prices and thresholds) and referral caps.
- Retention periods (ledger, payments, reports, acceptances, call history, fraud signals and fingerprints) and whether data is erased or de-identified after closing.
- Server locations and transfer safeguards; analytics or advertising tools used.
- Confirm no call recording, no stored card numbers, sign-up IP storage, story lifetime, no email login.
Also needed for Play: the public website domain for the policy URLs, the final package id (`LUVZY_ANDROID_APPLICATION_ID`) and release keystore, and reviewer test credentials.

## D. OWNER DECISION REQUIRED

1. **Migrate the dev database `luvzy_db`.** Four additive migrations are pending there (`2026_12_22_000001` to `000004`: the holds table, fingerprint columns, an index, and dropping the holds table's own user foreign key). Until they run, host earnings, withdrawal and admin withdrawal pages on the running dev servers fail. Then run `php artisan payouts:fingerprint-backfill`. **Done on 2026-12-22 with owner approval**: backup `db-backups/luvzy_db-before-owner-decisions-2026-12-22.sql`, migrations ran in batch 6, backfill fingerprinted 1 account, and financial tables were unchanged (see `owner-decisions-2026-12-22.md`). Items 2 and 3 are also covered there.
2. **F1-b hold-back.** A chargeback that arrives after a completed payout cannot be recovered automatically. Holding back earnings funded by very recent purchases would close this, but it changes the instant-withdrawal rule.
3. **Alert and warning thresholds.** The values in `config/fraud.php` and `WithdrawalRiskPresenter` are conservative starting values, not tuned on data.
4. **Reviewer test login.** Production has no demo OTP. Play reviewers need a working login: a fixed reviewer OTP or a reviewer account process is a security trade-off for you to decide.
5. **Delete unused `lang/en/legal.php`.** It has no consumer and holds old text.
6. **Play Billing and the referral threshold.** Only Razorpay purchases count toward the ₹500 referral threshold today. If Play Billing is added, decide how its purchases count (payment work is reserved to you).
7. **Store listing copy and category.** Drafts are in the checklist (`a2-copy-review.md` recommends declaring Dating). Confirm the category and wording.
8. **Host re-acceptance.** The host terms version changed to `2026-12-22`, so every host must accept the terms again before going online or withdrawing. This is the intended mechanism; confirm the timing.
9. **Default host commission in the margin guard.** `finance.default_host_commission_percent` is not used by billing; if it is set above every plan's commission, every pack or plan save asks for the negative-margin confirmation.

## E. TECHNICAL ISSUES STILL UNRESOLVED

- **Independent non-Anthropic review not done.** Three attempts failed (usage limit, timeouts). All reviews were by Claude agents.
- **F6 Agora NCS.** Call billing relies on app heartbeats; confirming Agora join and leave events (codes 103/107) needs a staging environment.
- **Refresh query performance on MySQL** (see round 5 verification below for the EXPLAIN result).
- **Low residuals in the fraud protections:** listed at the end of the status table in `combined-fraud-review-2026-12-22.md`.
- **Pending-dispute holds** cover the full attribution while a dispute is open (by design, owner decision 1 in the design doc).
- **`recordRealizedLoss`** checks then inserts without a unique index; a concurrent duplicate alert is possible (alert only, no money).
- **Signals and network prefix false positives:** shared /24 networks (mobile carrier NAT) can link unrelated users. Flags are informational.
- **App:** APP-RING-01 and the architecture lows from earlier audits; the 16 KB page alignment is unverified until a Play upload.
- **Not exercised in a browser:** the admin Withdrawals and Referrals pages (the dev database lacks the new tables, see D1) and the logged-in website `/home` hero. Covered by feature and component tests only. The app hero and earnings line were not checked on the phone (no new APK was built: C: has about 1.5 GB free).
- **Hold created between approval and transfer:** it shows on the withdrawal page and in the mark-paid dialog, but nothing forces the admin to re-open the page before making the manual bank transfer.
- **Production migration:** `2026_12_22_000003` adds an index to the large `wallet_ledger_entries` table; run it in a quiet window.
- **Public legal pages** still show `[INSERT …]` and `[OWNER INFORMATION REQUIRED …]` placeholders; they must not go live until section C is filled in.
- **Disk space:** C: has about 1.5 GB free. Builds and full test runs may fail until space is freed.

## Files changed for this brief

Backend (`luvzy-backend`):
- New: `database/migrations/2026_12_22_000001_create_referral_earning_holds_table.php`, `2026_12_22_000002_add_account_fingerprint_to_host_payout_accounts.php`, `2026_12_22_000003_round3_hold_lock_order_and_payout_fingerprints.php`, `2026_12_22_000004_add_bank_fingerprint_to_host_payout_accounts.php`; `app/Models/ReferralEarningHold.php`; `app/Services/Referrals/ReferralEarningsHoldService.php`; `app/Services/Admin/ReferralHoldPresenter.php`, `WithdrawalRiskPresenter.php`; `app/Services/Fraud/HostPayerLinkService.php`, `PayoutAccountFingerprintService.php`, `HostGiftAnomalyDetector.php`, `CoinMarginGuard.php`; `app/Console/Commands/BackfillPayoutAccountFingerprints.php`; `app/Http/Requests/Admin/Concerns/ConfirmsNegativeMargin.php`; `config/fraud.php`; `tests/Support/PayoutAccountFixture.php`.
- Changed: `app/Services/HostWithdrawalService.php`, `app/Services/Admin/WithdrawalReviewService.php`, `app/Services/Admin/AdminUserDetailsService.php`, `app/Services/Admin/ReferralAdminPresenter.php`, `app/Services/Referrals/{ReferralRewardService,ReferralActionRejected,UserRiskSignalRecorder}.php`, `app/Models/ReferralEvent.php`, `app/Console/Commands/{ReconcileReferrals,AuditPaymentConsistency}.php`, `app/Services/Payments/PaymentAnomalyService.php`, `app/Services/Wallet/EarningsHoldService.php`, `app/Services/Auth/CustomerRegistrationService.php`, `app/Http/Controllers/Admin/{WithdrawalController,ReferralController,UserController,CoinRevenueController,CoinPackageController,HostCallPlanController}.php`, `app/Http/Controllers/Api/HostEarningsController.php`, `app/Http/Controllers/Api/App/PushDeviceController.php`, `app/Http/Requests/Admin/{UpdateWithdrawalStatusRequest,UpdateWithdrawalSettlementRequest,UpdateCoinRevenueSettingsRequest,SaveCoinPackageRequest,SaveHostCallPlanRequest}.php`, admin pages `resources/js/pages/Admin/Withdrawals/{Show,Index}.tsx`, `Referrals/{Show.tsx,referralLabels.ts}`, `Users/Show.tsx`, `CoinPackages`, `HostPlans`, `CoinRevenue`, `Payments/Webhooks`, `resources/js/types/admin.ts`.
- Legal and copy: `resources/documents/{terms-of-service,privacy-policy,community-guidelines,faq}.json`, `lang/en/help.php`, `lang/en/home.php`, `config/legal.php`, `tests/Fixtures/legal/terms-of-service.original.json`.
- Tests: new `tests/Feature/Referrals/{ReferralEarningHoldTest,ReferralEarningHoldRound3Test,ReferralEarningHoldRound4Test}.php`, `tests/Feature/Referrals/Concerns/ReferralHoldFixtures.php`, `tests/Feature/ReferralEarningHoldWithdrawalTest.php`, `tests/Feature/Admin/{AdminReferralEarningHoldPagesTest,AdminWithdrawalFraudProtectionsTest,AdminWithdrawalFraudRound3Test,AdminWithdrawalFraudRound4Test,AdminWithdrawalFraudRound5Test}.php`, `tests/Feature/Fraud/*`, `tests/Feature/FinancialMySqlReferralEarningHoldRaceTest.php`; changed `tests/Feature/Concerns/FinancialMySqlHarness.php`, `tests/Support/FinancialMySqlWorker.php`, `ReferralReversalTest`, `ReferralAttributionTest`, the host-terms version constants in five tests, and fixtures in six withdrawal tests.
- Docs: this file and the five records listed at the top.

App (`luvzy-app`): `lib/core/text/app_text.dart` (hero, deletion message, under-review line), `lib/modules/legal/document/presentation/widgets/legal_placeholders.dart` (host terms version), earnings models (`referralReviewBalance` in `withdrawal.dart` and `lib/modules/earnings/data/models/earnings_models.dart`), `lib/modules/earnings/earnings/presentation/widgets/earnings_balance_card.dart`; tests `test/journeys/journeys.dart`, `test/modules/home/home_page_test.dart`, `earnings_pages_test.dart`.

Website (`luvzy-website`): `src/app/App.tsx` (hero, earnings under-review line), `src/text/generated/en.json`, `src/app/{TermsOfServicePage,PrivacyPolicyPage,CommunityGuidelinesPage}.tsx`, `src/services/customerApi.ts` (type field); tests `tests/home.test.tsx`, `tests/hostTerms.test.tsx`, `tests/hostTermsA11y.test.tsx`, `tests/pendingEarningsAndPackBlock.test.tsx`.

## Round 5 verification (final)

- Tester: SQLite hold and fraud files 151 tests, 1149 assertions, pass (13 skipped are the MySQL race cases). MySQL financial suite 110 tests, 3243 assertions, pass. On MySQL: AdminWithdrawalFraudRound5Test 8, AdminWithdrawalFraudRound4Test 14, ReferralEarningHoldRound4Test 9, pass. Full SQLite suite: 3406 tests, 54583 assertions, 1 failure (AUD-023), 111 skipped. Pint and tsc pass. 3 mutation checks caught.
- EXPLAIN on the synthetic MySQL database: the refresh query's call branch uses the unique `idempotency_key` index for the debit side; the earning side uses the `(wallet_account_id, created_at)` index. The chat branch plan was not checked on seeded data.
- Reviewer and security (combined): PASS, no critical, high or medium findings. Two lows fixed by the lead afterwards: the class comment, and the open-request total now uses `HostWithdrawalService::RESERVED_STATUSES` (Round 3, 4 and 5 fraud tests, the protections test and the hold withdrawal test re-run: pass).
- Judge (final gate against the brief): **PASS**. Re-ran tests/Feature/Referrals 169, tests/Feature/Fraud 32, the six admin hold/fraud files, ReferralEarningHoldWithdrawalTest 7, HostTermsAcceptanceTest 33, pint, tsc, website home/host-terms/earnings tests 97: all pass. Confirmed no ledger or balance writes in hold code, additive migrations, approved rules unchanged, hero replaced, no invented company details, nothing claimed submitted to Play. Two report wording points were corrected.
- Older design point recorded (not a round 5 change): the funding window assumes payouts took the oldest money first, so after a paid withdrawal whose flags were acknowledged, the next withdrawal can show only newer payers.
