# Razorpay integration checkpoint (started 2026-11-30, Claude lead)

Resume from here after an interruption. Do not repeat completed steps. Nothing is committed or pushed:
the owner must approve any commit, push, deploy or Live Mode switch.

## Baseline found (already implemented before this task, keep)

- Backend: `CoinPurchaseService` (orders, verify, idempotent `settleWithOutcome` with ledger key
  `coin-purchase:{id}`, demo purchases), `RazorpayClient` (REST via Laravel Http, never logs secrets),
  `RazorpaySignature`, `RazorpayWebhookProcessor` (event-id dedupe in `payment_webhook_events`,
  payment.captured / order.paid / payment.failed / refund.processed / refund.failed / dispute events),
  `CoinPurchaseRefundService` (admin refunds, reserve-before-gateway, X-Refund-Idempotency),
  `EarningsHoldService` (dispute/clawback-shortfall holds), admin Payments Index/Show + refunds.
  Webhook route: `POST /api/v1/payments/razorpay/webhook` (kept; no duplicate route).
- Website: Standard Checkout on `/wallet` (`CoinPackagesPage` in `src/app/App.tsx`, `src/services/razorpay.ts`).
- Flutter: Razorpay checkout flow behind `RazorpayGateway` (razorpay_flutter 1.4.7), gated only by server `payments.enabled`.

## Gaps this task closes (plan)

1. Config: RAZORPAY_ENABLED / MODE / CURRENCY / WEBSITE_ENABLED / ANDROID_ENABLED / IOS_ENABLED wired in
   `config/services.php`; mode guard (key prefix must match mode; live refused outside production);
   currency guard; `.env.example` placeholders.
2. Platform enforcement server-side: website = session request, app = Sanctum token (+ `X-Client-Platform`
   android|ios, default android). Android also needs GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED=true.
3. Official SDK `razorpay/razorpay` for signature verification (REST calls stay on Laravel Http: fakeable, timeouts).
4. Purchases record `mode` and `platform`; reconcile/verify/webhook never touch another mode's purchase.
5. Webhook: persist minimal event, ack 200 fast, process in a queued job; payment.authorized and
   refund.created handled; replay; attempts/last_error; status never regresses.
6. Shared finalization `CoinPurchaseService::finalizePayment()` used by verify, webhook (authorized) and reconciliation.
7. Scheduled reconciliation `payments:reconcile-razorpay` (pending orders via GET /orders/{id}/payments,
   stuck webhook events, expiry -> `expired` status; a late capture still credits).
8. Realtime: `MemberPageUpdated(user, ['wallet', ...])` after commit on credit and refund clawback.
9. Admin: mode/platform/expired filters, CSV export, webhook event log + replay, reconcile-now, monitoring
   cards, permission `payments.reconcile`, audit log.
10. Website: payment history (GET /wallet/orders), platform/unavailable messaging; Razorpay preferred over demo.
11. Flutter: `X-Client-Platform` header, compile-time `LUVZY_RAZORPAY_CHECKOUT` (default false) double lock,
    Play user-choice-billing contract (token passthrough), disabled by default.
12. Play external transaction reporting contract (backend columns + reporter that refuses until configured).
13. Tests incl. MySQL verify-vs-webhook race; docs `docs/razorpay-integration.md`.

## Progress log

- [x] Step 0 analysis (2026-11-30)
- [x] Step 1 backend foundation (config, mode, platform, SDK razorpay/razorpay 2.9.3, migration 2026_11_30_000003, wallet API, Play contract). Payment filter 123 pass; full suite 1221, only AUD-023 finfo failure.
- [x] Step 2 backend webhook queue + finalization + reconciliation + realtime
- [x] Step 3 admin (export, reconcile-now, webhook monitor + replay, payments.reconcile)
- [x] Step 4 website: Payment history section, unavailable note, types (wallet.test.tsx 19/19, lint ok, build ok)
- [x] Step 5 Flutter: X-Client-Platform header, LUVZY_RAZORPAY_CHECKOUT double lock (default off), AlternativeBillingChoice seam (analyze ok, tests 275 + 1 known chat polling flake)
- [~] Step 6 tests (tester running; reviewer FAIL: 1 high + 3 medium; security PASS: 1 medium + 3 low; second-opinion BLOCKED: OpenCode timeouts) (tester), MySQL concurrency, reviews (reviewer, security, second-opinion), judge
- [~] Step 7 Test Mode e2e on isolated stack (2026-11-30, real Razorpay TEST API, no real money):
  - PASS: order #10 created via Razorpay test API, Standard Checkout, mock bank Success, verify -> server fetch+capture -> +100 coins once (640->740), ledger coin-purchase:10, toast after backend confirmation, mode=test platform=website.
  - PASS: order #11 mock bank Failure -> /failure recorded, no credit.
  - SIMULATED (local signed delivery, real payment data): payment.captured + order.paid + duplicate -> credited once; tampered body / bad signature -> 400 and not stored. Queue: database + queue:work.
  - NOT DONE: actual Razorpay -> webhook delivery (no tunnel installed; needs zrok account + Dashboard webhook URL by owner).
  - Note: one MemberPageUpdated broadcast job failed with SQLite 'database is locked' (scratch SQLite only); credit unaffected.
- [x] Fix round 1 (R1-R7 reviewer, S1-S3 security) applied: 188 targeted pass; full 1293 (only AUD-023); MySQL 32 pass.
  - Incident: implementer added body_sha256 to dev DB luvzy_db by hand; reverted by lead (0 rows), migrate --pretend clean.
- [x] e2e rerun on fixed code: order #13 real test checkout +100 once (740->840); simulated webhooks incl. same-body-new-id -> duplicate; 1 ledger entry.
- [x] Fix round 1 re-test PASS (MySQL 33 incl. two-authorized-one-capture race x11; real database-queue retry/unique/replay) and re-review PASS (4 lows).
- [x] Fix round 2 (L1 lost-capture refetch under lock, L2 uniqueFor 28800, L3 replay releases unique lock, L4 unique (provider, body_sha256)): 193 targeted, MySQL 33, full 1299 (only AUD-023). Re-review PASS.
- [x] UI verification PASS (admin list/export/detail/reconcile/webhooks, website Payment history 360/768/1280, 0 secrets in HTML). Copy nits fixed (iOS label, idempotent reconcile message).
- [x] Second-opinion: NOT OBTAINED (OpenCode free models timed out twice; Codex not installed; other providers disabled).
- [x] Judge (Fable) PASS for the code gate (Test Mode, disabled-by-default platforms). Cleanups applied after: $hidden Play token, comment fix; payment filter 207 pass.
- [x] Final report delivered 2026-11-30. NOTHING COMMITTED OR PUSHED (owner approval required).

## Exact next task (owner-dependent)
1. Owner reviews the diff and approves commit/push per repo (backend, website, app).
2. Real Test Mode webhook delivery: install zrok, `zrok enable <token>`, `zrok share public http://127.0.0.1:8010`, add the
   https URL + `/api/v1/payments/razorpay/webhook` as a TEST webhook in the Razorpay Dashboard with the events in
   docs/razorpay-integration.md, run `php artisan queue:work`, buy a pack on /wallet, confirm `/admin/payments/webhooks`
   shows payment.captured/order.paid processed; then a test refund from admin -> refund.created/processed.
3. Owner decisions: SDK scope (signatures via SDK, REST via Laravel Http), second opinion waiver, refund policy, iOS/Android plans.
4. Unrelated pre-existing: luvzy-app/pubspec.yaml:33 declares missing assets/video/ (clean APK build fails).
- [x] Docs: docs/razorpay-integration.md (operator guide); payments-and-calls-api.md stale 409/payments/summary claims fixed.
- [ ] Final report

## Security audit round (started 2026-12-01) — checkpoint

- [x] Inline secret scan: git history (3 repos), website dist, admin build, app build, storage/logs: 0 key id / key secret / webhook secret matches.
- [x] Security audit (OWASP ASVS / API Top 10) PASS: SEC-01 medium (stale order replay / disabled package checkout), SEC-02 medium (no admin MFA; owner decision), SEC-03 low (webhook throttle needs TRUSTED_PROXIES), SEC-04 low (client-declared platform), SEC-05 low (unbounded admin wallet date range), HARD-1 (base_url https in production).
- [x] Gaps G1-G7 implemented (refund reconciliation, webhook 413 cap, payload shape 400, throttle 600/min, payments:audit-consistency daily, payments:detect-anomalies hourly + admin alerts, payments log channel, deadlock attempts:3). 218 targeted + 51 MySQL pass. New migration 2026_12_01_000001 (payment_signature_failures, payment_alerts).
- [x] Website: resume confirming a recent processing order after refresh/restart (wallet tests 21/21).
- [x] REAL Test Mode: cancelled checkout (order #26) -> failure recorded, no credit. Admin partial refund Rs10 on order #10 -> Razorpay test refund -> settled by payments:reconcile-razorpay WITHOUT webhook -> 50 coins clawed back once (840->790); rerun idempotent; payments:audit-consistency 0 discrepancies.
- [~] Fix round A (SEC-01, SEC-05, HARD-1) running; tester deterministic MySQL suite running.
- Note: DemoMembersSeederTest fails intermittently on Windows (fake-disk path differs per run); seeder/test untouched; environment flake.
- [x] Fix rounds A, B, C, D (+ J5 real-API collection fix, C1) applied; final judge round 3 PASS (2026-12-01). Ratings and verdict: razorpay-security-audit.md section 9. Nothing committed.
- Next (owner): approve commits; real webhook delivery via zrok + Dashboard; SEC-02 MFA decision; Live Mode prerequisites (razorpay-production-checklist.md).

## Final hardening round (2026-12-01) — checkpoint

- [x] Baseline committed + pushed: backend d8df96d, e16e8dc, d1702c8; website 9ee4c6b; app 544fe07.
- [x] SEC-03/SEC-04 implemented (trusted-proxy opt-in + logging, payment limiters, security:check-deployment, single app channel). Uncommitted.
- [x] SEC-02 admin TOTP MFA + step-up implemented (pragmarx/google2fa 9.1, bacon-qr-code 3.1). Uncommitted. Reviews: security PASS (M1, M2 + lows), correctness FAIL on 4 mediums -> fix round pending.
- [~] Fraud controls + discrepancy workflow (implementer running).
- [x] REAL Razorpay webhook delivery VERIFIED (provider-originated, Razorpay-Webhook/v1, signed) through zrok v2 (zrok2 2.0.11, checksum verified) -> isolated webhook-only gateway (php -S 127.0.0.1:8020, router allows only POST /api/v1/payments/razorpay/webhook; everything else 404 publicly) -> isolated stack (scratch SQLite, database queue + worker):
  - First deliveries arrived UNSIGNED (Dashboard webhook saved without a secret: "Secret: Not provided") -> correctly rejected 400, nothing stored. Owner then saved the secret.
  - Order #33: payment.authorized + payment.captured + order.paid signed, 200, processed by queue (attempts=1), 1 ledger credit alongside the checkout callback.
  - Order #34: checkout callback BLOCKED (simulated lost callback) -> real webhooks alone credited once (+100).
  - Order #35: real payment.failed signed -> failure_recorded, no credit.
  - Order #33 refund Rs10 via admin (after real MFA enrolment in browser): real refund.created (refund_linked) + refund.processed (refunded) -> 50 coins clawed back once; reconcile + audit-consistency afterwards: 0 changes, 0 discrepancies.
  - Order #36: gateway held one payment.captured response 8 s (> Razorpay 5 s timeout) -> Razorpay redelivered the same event id U6fYJKjJ1DmKuj -> stored once, credited once (real provider duplicate).
  - Scheduler: `php artisan schedule:run` executed payments:reconcile-razorpay (DONE).
- [x] Browser MFA: forced setup (QR + manual key) -> recovery codes -> dashboard; second session with password only -> /admin/mfa/challenge.
- INCIDENT (2026-12-01): the independent tester ran `migrate:rollback --step=12` + `migrate` against the dev DB `luvzy_db` (env-var mapping mistake) despite instructions. Impact assessed by lead: rollback dropped only `call_minute_reversals`, which was empty (backup taken at 11:12 before any change also has 0 rows; its down() refuses to drop non-empty data); the 12 pending migrations are now applied in batch 2 (planned anyway after the backup). No data loss. Backup: C:\Users\user\.luvzy\backups\luvzy_db-before-razorpay-mfa-20261201-111225.sql (67 tables, --set-gtid-purged=OFF). Lesson: tester briefs must pass the synthetic DB as explicit DB_* overrides and abort when the resolved database name is not luvzy_financial_test_*.
- [x] Verification round: tester (full 1460 / only AUD-023; MySQL 52 x3; tsc/build/pint/composer audit pass; added AdminStepUpCompletenessTest), security re-review PASS (N1 medium, N2/N3 low), correctness re-review PASS (2 medium, 3 low), browser PASS (MFA challenge/step-up/no-store/security/admins/wallet; review dialogs + payout-details NOT TESTED for lack of data).
