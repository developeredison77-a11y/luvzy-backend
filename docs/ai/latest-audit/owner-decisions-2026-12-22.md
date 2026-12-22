# Owner decisions: execution report (2026-12-22)

Brief: "LUVZY — Execute Owner Decisions and Complete Remaining Audit Items" (items 1 to 9). Nothing is committed or pushed. Razorpay stays in Test Mode. No ledger, wallet, payment or withdrawal record was changed.

## 1. Item status

| # | Item | Status |
|---|---|---|
| 1 | Dev database migrations + fingerprint backfill | COMPLETED AND VERIFIED (admin withdrawal detail page not renderable: no withdrawals exist on the dev DB) |
| 2 | F1-b recent-purchase hold | NOT IMPLEMENTED — EXPLICITLY NOT APPROVED (audit and proposal: `f1b-recent-purchase-hold-proposal-2026-12-22.md`) |
| 3 | Alert thresholds | COMPLETED AND VERIFIED (monitoring only; not validated against production traffic, none exists) |
| 4 | Play reviewer login | COMPLETED — TESTING REQUIRED, and BLOCKED — OWNER DECISION REQUIRED to enable (code is in place and disabled by default) |
| 5 | Remove unused `lang/en/legal.php` | COMPLETED AND VERIFIED |
| 6 | Play Billing and ₹500 referral threshold | BLOCKED — OWNER DECISION REQUIRED (PAYMENT OWNER DECISION REQUIRED; audit: `referral-qualification-payments-2026-12-22.md`) |
| 7 | Play Store listing | BLOCKED — PLAY DEVELOPER ACCOUNT ACCESS REQUIRED (draft ready: `play-store-listing-2026-12-22.md`; 9 owner decisions) |
| 8 | Host terms re-acceptance | COMPLETED AND VERIFIED (automated tests; not exercised on a phone) |
| 9 | Margin guard default commission | COMPLETED AND VERIFIED |

## 2. Item details

### Item 1: dev database
- Identity checked before any change: `APP_ENV=local`, database `luvzy_db`, server `DESKTOP-K9MFEIP:3306`, MySQL 9.7.1. Not production.
- Backup: `Luvzy/db-backups/luvzy_db-before-owner-decisions-2026-12-22.sql` (746 KB, 93 tables, dump completed).
- The four migrations `2026_12_22_000001` to `000004` were read first and are additive (new table, new nullable columns, an index, dropping a foreign key on the new table only). `php artisan migrate` ran them as batch 6. Migration history was not edited by hand.
- `php artisan payouts:fingerprint-backfill`: "1 account(s) fingerprinted, 0 skipped". Second run: 0 and 0 (idempotent).
- Fingerprint check: 1 payout account, 1 match, 0 mismatches, 0 null, 0 empty, 0 shared values.
- Before/after row hashes of users, wallet_accounts, wallet_ledger_entries, withdrawal_requests, withdrawal_status_histories, withdrawal_payout_details, host_payout_accounts (original columns), coin_purchases, referral_rewards, referrals, call_sessions, call_minute_reversals, user_agreement_acceptances, host_call_plans and coin_packages: all unchanged.
- Running dev servers: host earnings overview, statistics, chart, transactions, withdrawal eligibility, withdrawal list, payout account (masked) and `auth/me` all returned 200 with a temporary token (revoked afterwards). Admin `/admin/withdrawals`, `/admin/referrals` and `/admin/users/1` rendered 200.

### Item 2: F1-b
Audit and proposal only. Nothing implemented. See the proposal file.

### Item 3: alert thresholds
- `config/fraud.php`: `pair_coins_24h` 5000 to 10000; `host_single_payer_share_7d.min_total_coins` 3000 to 5000. Environment overrides kept. Alerts only: nothing suspends, blocks or freezes.
- Rationale and every threshold location: `alert-thresholds-2026-12-22.md`.
- Owner decision flagged, not changed: the Razorpay fraud controls in `config/services.php` (5 signature failures pause coin orders for 60 minutes; 15 orders pause for 30 minutes) do pause purchases. They are payment configuration, so they were left as they are.

### Item 4: Play reviewer login
- Login only, for one existing active account on an allowlisted phone, while `PLAY_REVIEWER_LOGIN_ENABLED=true` and before an absolute expiry (ISO-8601 with offset, at most 30 days ahead). No SMS is sent. The 6-digit code is checked against a password hash in the environment. It is never stored in the code base or logged.
- All OTP limits still apply. After 20 wrong reviewer codes in total the path switches off. It cannot create an account, link a phone or delete an account. Ordinary users are unaffected.
- `php artisan security:check-deployment` warns when it is on and fails on a missing, relative or too-distant expiry, no phones, or a non-password hash. It also fails if the demo OTP is on outside local/testing.
- Steps and what the owner must provide: `play-reviewer-access.md`.

### Item 5: `lang/en/legal.php`
No `__('legal.…')`, `trans`, `@lang` or `Lang::get` use in the backend, website or app, and no build or deploy reference. All `legal` references are `config('legal…')` (`config/legal.php`, kept). The file was deleted; route list and tests pass.

### Item 6: Play Billing and ₹500 threshold
Audit only. Today only Razorpay payments count (website, and Android under User Choice Billing). Play Billing is not implemented, so it is excluded. The amount counted is the pack price paid, minus refunds and pending refunds, with disputes excluded, cumulative, compared with `>= 50000` paise. GST only affects admin revenue reports. Decision table A to D in the audit file. PAYMENT OWNER DECISION REQUIRED.

### Item 7: Play Store listing
Draft only: category Dating, title, short and full descriptions, screenshot plan and claim review. It describes chat, audio and video calls and gifts plainly, without referral rewards or misleading claims. Not published.

### Item 8: host terms re-acceptance
The lock already existed (version `2026-12-22`, append-only acceptances, website and app acceptance screens). This round closed the gaps:
- A locked host can still use her account, earnings, withdrawals, payout account, notifications, notification preferences, block/unblock/report, and other members' photos on those pages.
- An ongoing call is never cut by the lock. Show, heartbeat, end and token renewal stay open. Starting, answering and listening for incoming calls stay refused (403 `host_terms_required`). Token renewal is refused unless the call is ongoing, so she cannot join a ringing call either.
- Refused for a locked host: going online in lists, being called, new chats, gifts (409 to the sender, without revealing why), gift requests, likes, interests and follows (404), "host is online" pushes, and the Spotlight online flag. The ring-device sweep does not switch her offline.
- After she accepts, she is visible and reachable again. Acceptance is idempotent: old-version rows are kept and repeat accepts add no rows.
- App (`gate_redirect.dart`) and website (`App.tsx`) allow the same pages. In the app the live call page also stays open under the lock, so a lock that arrives mid-call does not hang up the call. The "request gift" button is shown disabled for a locked host (`can_request` is false from the next call refresh).
- Commission, withdrawal eligibility and payout timing are unchanged.

### Item 9: margin guard
`finance.default_host_commission_percent` is not used by billing (billing uses each plan's commission snapshot), so the guard no longer uses it. A save needs confirmation only when the result is a negative margin and it was not negative before, or it became worse. Normal saves do not prompt. The backend re-checks inside the transaction (now locking all plan and pack rows) and records an audit row only when confirmation was needed.

## 3. Files changed (this brief)
Backend:
- `app/Http/Middleware/EnsureVerifiedMember.php`: host-terms allowlist (safety, notifications, call show/heartbeat/end/token, profile photo).
- `app/Services/Calls/CallGiftService.php`: refuse gifts and gift requests for a locked host.
- `app/Services/Calls/CallPayloadBuilder.php`: no gift-request option for a locked host.
- `app/Services/Calls/CallService.php`, `CallException.php`: token renewal for a locked host only on an ongoing call.
- `app/Services/Calls/CalleeReachability.php`: reachability excludes locked hosts (presence unchanged).
- `app/Services/Calls/RingDevicePresence.php`: sweep skips locked hosts.
- `app/Http/Controllers/Api/Website/Home/HomeController.php`: like, interest and follow refuse a locked host.
- `app/Services/Fraud/CoinMarginGuard.php`, `app/Http/Requests/Admin/Concerns/ConfirmsNegativeMargin.php`, `app/Http/Requests/Admin/UpdateCoinRevenueSettingsRequest.php`, `app/Http/Controllers/Admin/CoinRevenueController.php`: margin guard.
- `config/fraud.php`: alert thresholds.
- `app/Services/Auth/OtpChallengeService.php`, `config/auth.php`, `.env.example`, `app/Console/Commands/CheckDeploymentSecurity.php`: reviewer login (disabled).
- Deleted `lang/en/legal.php`.
- Tests: new `tests/Feature/HostTermsReacceptanceTest.php`, `tests/Feature/Fraud/MarginGuardDefaultCommissionTest.php`, `tests/Feature/Auth/PlayReviewerLoginTest.php`; updated `HostTermsAcceptanceTest`, `DeploymentSecurityCheckTest`, `Fraud/HostGiftAlertsTest`, `FraudRound3Test`, `AdminWithdrawalFraudRound4Test`, `Admin/AdminHostPresenceAlertsTest`.
- Docs: this file, `f1b-recent-purchase-hold-proposal-2026-12-22.md`, `referral-qualification-payments-2026-12-22.md`, `alert-thresholds-2026-12-22.md`, `play-reviewer-access.md`, `play-store-listing-2026-12-22.md`; `release-blockers-2026-12-22.md` D1 and `handoff.md` updated.

App: `lib/modules/auth/gate/gate_redirect.dart`, `test/modules/auth/gate_redirect_test.dart`.
Website: `src/app/App.tsx`, `tests/hostTerms.test.tsx`.

## 4. Tests
All runs were done in this session on this Windows machine by separate tester agents. The full-suite numbers are from after fix rounds 1 and 2. The judge fix (round 3) was checked with the targeted suites listed below.
- Backend full SQLite suite: 3469 tests, 1 failure (known Defender `QaStoriesVisibilityTest` "php as jpg", environmental), 111 skipped.
- Backend MySQL financial suite (synthetic database): 110/110.
- `HostTermsReacceptanceTest` 15/15 (includes the both-prefix token refusal and the gift-request option tests added after the full run). `PlayReviewerLoginTest` 24, `DeploymentSecurityCheckTest` 20, `MarginGuardDefaultCommissionTest` 10, Fraud and call suites: pass.
- Mutation checks: removing each fix (host-terms gift refusal, call allowlist, token guard, strict expiry, wrong-code cut-off, like/follow refusal, reachability filter, photo allowlist, sweep skip) made its test fail.
- Pint: pass on all changed PHP files. `php artisan security:check-deployment`: exit 0. `route:list`: 432 routes.
- Website: vitest 678/679 (the known `likedYou` flake, passes alone 30/30), `tsc --noEmit` pass, `npm run build` pass (with placeholder production env values).
- Flutter: `flutter analyze` no issues; `test/modules/auth/` 196 pass (after the judge fix); full suite 2788 pass, 18 skipped (before the judge fix; not re-run).
- After the judge fix (`CallPayloadBuilder.php` plus the app gate change): `HostTermsReacceptanceTest` 15/15, `CallApiTest` 55/55, `CallGiftApiTest` 20/20, pint pass, `flutter analyze` no issues.
- Not run: the full backend and Flutter suites after the judge fix; no on-device test of the host terms flow.

## 5. Reviews
- Reviewer: PASS on the first pass (1 medium, 2 low). Re-review of fix round 1 found a high: blocking token renewal still dropped a locked host from a paid call. Fixed in round 2.
- Security: PASS (1 medium: relative expiry kept the reviewer login on forever; 4 low). All fixed, except response-time padding for the reviewer phone, which is documented as a residual risk.
- Second opinion (non-Anthropic model): BLOCKED. All three OpenCode models timed out.
- Judge: NEEDS-FIX on the first pass (the app redirected the live call page to the Host Terms page when a lock arrived mid-call, which hung up the call). Fixed in the app gate and the call payload. Re-check: PASS (the live call page stays open under the lock, a locked host gets no gift-request option, and new calls stay refused).

## 6. Unresolved risks
- Reviewer login: the reviewer phone can be told apart by response time (no SMS call). Keep it to one phone and a short window.
- Margin guard: plan and pack editors check the margin only before their own transaction. Two admins saving at the same moment could still produce an unconfirmed negative margin. Billing is unaffected.
- The host terms flow was not exercised on a phone this round.
- A chargeback after a completed payout is still not recoverable automatically (item 2).
- Backend test `QaStoriesVisibilityTest` "php as jpg" fails on this Windows machine (Defender). Run it on Linux before release.

## 7. Owner actions
1. Item 2: approve or reject the targeted hold (N days, exemptions, Terms wording).
2. Item 3: decide whether the Razorpay order pauses stay on.
3. Item 4: choose the reviewer account and phone, set a 6-digit code, hash it, set an absolute expiry of 30 days or less, and enable it only for the review window (see `play-reviewer-access.md`).
4. Item 6: choose option A to D for Play Billing and the ₹500 threshold.
5. Item 7: confirm the listing wording (9 decisions) and give Play Console access.
6. Commit and push when reviewed (push deploys to production).
