# Razorpay security audit (2026-12-01)

**macOS continuation, 2026-12-01:** The Windows-specific "nothing committed/pushed" and "webhook blocked" statements below are historical. Backend transfer commit `a9c035e` is present; real provider-originated Razorpay Test Mode callbacks and redelivery already passed on the former isolated Windows stack (section 7 of `razorpay-test-mode-verification.md`). Codex identified and fixed CR-1–CR-5. On the combined tree after owner-confirmed Claude API edits, the lead-run backend SQLite suite passed **1,532 tests/25,508 assertions** and the isolated MySQL financial suite passed **60 tests/1,336 assertions**. Independent GitHub Actions [run 46713432085](https://github.com/developeredison77-a11y/luvzy-backend/actions/runs/46713432085) at committed backend `8b01efa` migrated a new synthetic MySQL database and passed **60 tests/1,336 assertions with zero skips/failures**. Website commit `6def081` passed the standard parallel suite **465/465** plus build and lint. Independent read-only correctness/security reviewers found no new confirmed high/critical issue in the scoped financial diff. The prior judge recheck found no new code defect; the subsequently completed CI run addresses its independent-MySQL condition. The fresh independent judge returned PASS for scoped Test Mode financial hardening after verifying the remote CI run and separate-process harness. No updated 9.5/10 rating or Live Mode readiness claim is made. Overall LUVZY verdict remains **NOT READY**. Mac zrok is not enabled, no tunnel is open, and mobile Razorpay remains disabled. See sections 5 and 16.6 of the issue/matrix companions for current evidence.

Status: audit record for the coin-purchase integration. Final judge round 3: PASS (deliverable). Test Mode website CONDITIONALLY READY; Live NOT READY.
Environment: local Windows dev, isolated SQLite stack with scratch DB, synthetic MySQL test DB for concurrency,
Razorpay **Test Mode only**. Nothing committed, pushed or deployed. Owner approval is required for any commit,
push, deploy or Live Mode switch.

Companion records:

- [razorpay-security-issues.md](razorpay-security-issues.md): every finding, with status and evidence.
- [razorpay-verification-matrix.md](razorpay-verification-matrix.md): owner audit sections 3 to 15, requirement by requirement.
- [razorpay-financial-concurrency.md](razorpay-financial-concurrency.md): MySQL race suite.
- [razorpay-test-mode-verification.md](razorpay-test-mode-verification.md): real Test Mode results and the blocked webhook step.
- [razorpay-production-checklist.md](razorpay-production-checklist.md): unchecked go-live list.
- Operator guide (setup, env, endpoints, runbooks): [../../razorpay-integration.md](../../razorpay-integration.md). Not duplicated here.
- Integration checkpoint (2026-11-30 build history): [razorpay-checkpoint.md](razorpay-checkpoint.md).

## 1. Scope

In scope:

- Backend: `CoinPurchaseService`, `CoinPurchaseRefundService`, `RazorpayClient`, `RazorpaySignature`,
  `RazorpayWebhookProcessor`, `ProcessRazorpayWebhookEvent` job, `RefundSettlementService`, `EarningsHoldService`,
  wallet and webhook routes, admin payments pages, `payments:*` commands, `payments` log channel.
- Website: Standard Checkout on `/wallet`, payment history, resume of a processing order.
- Flutter app: Razorpay gateway behind `LUVZY_RAZORPAY_CHECKOUT` (default off), `X-Client-Platform` header.
- Configuration, secrets handling, and the Test Mode end-to-end run.

Out of scope for this round:

- Agora media and paid-call enforcement, Android release signing, public legal text, physical phone testing.
  These are unrelated LUVZY release blockers tracked in `handoff.md`.
- `ENV-1` (Flutter `pubspec.yaml` asset path) and `ENV-2` (Windows test flakes, `AUD-023`). Pre-existing, unrelated.

## 2. Method and team roles

The round used one lead and specialist roles. Each role wrote its own evidence. Independent review results are
recorded in [razorpay-security-issues.md](razorpay-security-issues.md).

| Role | Work |
|---|---|
| Architecture review | Money flow, trust boundaries, state machines, failure modes. |
| Implementation | Applied fixes in small rounds. Each fix came with a regression test. |
| Defensive security | Code review against OWASP ASVS and API Top 10, secret scans, input and body limits, abuse paths. |
| MySQL concurrency tester | Deterministic race suite on a synthetic MySQL database (see `razorpay-financial-concurrency.md`). |
| Web and Flutter verification | Vitest, analyzer, tests, browser checks at 360, 768 and 1280 px. |
| Independent QA reviewer | Re-review of each fix round. Re-review only of changed hunks. |
| Judge | Final verdict against the owner's request. |

Cross-model second opinion: **not obtained**. OpenCode free models timed out twice and Codex is not installed
(`SO-1`, BLOCKED). This is a process gap, not a pass.

Live evidence came from real Razorpay Test Mode calls on the isolated stack. Webhooks were simulated locally with
signed bodies. Real webhook delivery from Razorpay was not done (see section 6).

## 3. Lifecycle and trust boundaries

```
Browser (session + CSRF)  ─┐                       ┌─ Razorpay REST (HTTPS, key id + secret, Laravel Http)
Flutter app (bearer)      ─┼─► Luvzy API ─────────┤
Admin (session + perms)   ─┘   (server decides     └─ Razorpay webhook ──► Luvzy webhook route
                               user, package,                              (HMAC on raw body, 413/400 gates)
                               price, coins)                                      │
                                                                                  ▼
                                                                  queued job ProcessRazorpayWebhookEvent
                                                                                  │
Scheduler: payments:reconcile-razorpay (5 min), payments:sweep-razorpay-refunds-disputes (daily 03:10), payments:audit-consistency (02:40), payments:detect-anomalies (hourly)
```

Trust rules the code applies:

1. The client never supplies a trusted price, coin count, currency or user id. The server snapshots the package.
2. Checkout signature (`order_id|payment_id`, HMAC-SHA256, constant-time compare) is checked before any fetch.
3. The server then fetches the payment from Razorpay and requires matching order id, amount, currency and a
   `captured` status before crediting. Razorpay is the source of truth for money.
4. Webhook bodies are authenticated on the raw bytes before any JSON work. They are used for identifiers and
   amounts. Reconciliation asks Razorpay directly.
5. `X-Client-Platform` is client-declared. It selects platform rules, but it is not a security boundary
   (`SEC-04`).
6. Secrets stay in the server environment. Admin pages and logs never show them.

## 4. Financial state machine

Order (`coin_purchases.status`):

```
created ─► processing ─► paid ─► partially_refunded ─► refunded
   │           │          │
   │           └─► failed ┘  (late capture still credits; failed is not final)
   └─► expired  (unpaid past RAZORPAY_ORDER_EXPIRY_MINUTES; a late capture still credits and raises an alert)
```

- `paid` is set only through `CoinPurchaseService::finalizePayment`, which is the single credit path. Ledger key:
  `coin-purchase:{purchase_id}`. A second payment on a credited order is recorded for manual refund, not credited.
- `expired` orders never capture an authorized payment (`expired_not_captured`).
- Status never moves backwards in the webhook path.

Refund request:

```
creating ─► requested ─► processed   (clawback once, key coin-purchase:{id}:refund:{refund_id})
    │           │
    │           └─► failed           (reservation released, coins untouched)
    └─► unknown  (Razorpay answer lost; settled by webhook or reconciliation)
```

- The local row is saved with the amount reserved before the gateway call.
- Only `refund.processed` (or reconciliation seeing `processed`) claws back coins.
- Shortfall (coins already spent) goes to an earnings hold for admin review. Nothing is deducted silently.

Dispute (`payment.dispute.*`):

- Open states: `created`, `under_review`, `action_required`. They pause the buyer's spending and hold paid hosts.
- `won` resumes the buyer's spending when no other open or lost dispute remains; host earnings holds stay until admin review. `lost` keeps holds. `closed` changes nothing.
- A late event never reopens a decided dispute. No automatic clawback. Admin decides.

## 5. Summary of results

- Integration review (2026-11-30): 1 high, 4 medium, 9 low findings. All FIXED AND VERIFIED with independent re-review PASS.
- Security round (2026-12-01): 30 findings: 1 high (G1), 7 medium, 22 low. Counts as in `razorpay-security-issues.md` section 3.
  - Fixed and verified: 27 of 30. G1 to G8, SEC-01, SEC-05 (N-01), HARD-1, R-M1, R-L1, R-L3, N-02 to N-06 (N-06 is docs), B-L1 to B-L3, J1 to J5.
  - Open, owner or deployment decision (3): `SEC-02` (medium, admin MFA, owner decision), `SEC-03` (low, TRUSTED_PROXIES, deployment), `SEC-04` (low, client platform, accepted while mobile is disabled).
  - Out of scope: `ENV-1`, `ENV-2`. Blocked: `SO-1`.
- Critical open: 0. High open: 0.
- Backend targeted payment filter: 297 tests (32 MySQL-skipped), OK.
- Backend full suite: 1381 tests, 1 failure (`AUD-023` 'php as jpg', unmodified, unrelated), 52 skipped.
- MySQL `FinancialMySql` suite (whole suite: call, chat, withdrawal and Razorpay; 26 of the 51 are Razorpay-specific): 51 passed, 3 of 3 runs.
- Website full Vitest suite 464/464; wallet 22/22; lint 0 errors; build ok.
- Flutter analyze: only the pre-existing `assets/video` warning. `flutter test` 277 (`chat_test` polling flake passes alone).
- Dependency audit: `composer audit` no advisories; `pnpm audit --prod` (website, backend) no known vulnerabilities.
- Secret scan: 0 matches for key id, key secret or webhook secret in git history (3 repos), website dist, admin build,
  app build, and `storage/logs`. Admin HTML contains no `rzp_test_` string.

## 6. Test Mode evidence and its limit

Real Razorpay Test Mode calls were made on the isolated stack: checkout, verify, server fetch and capture, credit once,
cancel, failure, and an admin partial refund settled without a webhook. Details: `razorpay-test-mode-verification.md`.

Not proven: that Razorpay can reach the local stack and deliver webhooks. All webhook cases were simulated with
signed bodies. Real delivery needs the zrok tunnel and a Dashboard webhook entry, owned by the owner. Status: BLOCKED.

## 7. PCI DSS note

Luvzy uses Razorpay Standard Checkout (hosted). Card data is entered on Razorpay's page and never reaches Luvzy
servers, the website, or the app. Luvzy stores only ids, amounts, statuses and error codes from webhooks, and
does not store card, bank, contact, wallet or notes data.

The expected PCI DSS scope is the SAQ A style of a merchant that outsources all card handling to a validated
provider. **This is not a compliance claim.** No PCI DSS assessment, attestation or SAQ was completed. The owner
must confirm the SAQ type with the acquirer or Razorpay, and must complete it before live payments.

## 8. Limits of this audit

This audit does not make the system unhackable. It is a point-in-time review of a defined scope, using test
accounts, a test provider mode, synthetic data and a local stack. Live Mode behaviour, production infrastructure,
network controls, third-party services and unreviewed code paths are not covered. Residual risks are listed in
`razorpay-security-issues.md` and in the operator guide section 12.

## 9. Ratings and verdict

> Superseded for the final hardening round by section 10. The table below is the round 3 record and is kept unchanged.

Final judge round 3 (2026-12-01): **PASS** for the payment-audit deliverable (rounds 1 and 2 were NEEDS-FIX; all items fixed).

| Area | /10 | Evidence (summary) |
|---|---|---|
| Payment architecture security | 8 | Server-side snapshot price, one credit path, signature then server fetch, shared settlement for webhook / reconcile / sweep. No cross-model review (SO-1). |
| API security | 7.5 | Auth, active and verified gates; 404 on foreign orders; webhook 413/400 gates; bounded admin ranges. SEC-03, SEC-04 open. |
| Webhook security | 7 | Raw-body HMAC, size cap, event-id + body-hash dedupe, idempotent queued job. Real Razorpay delivery BLOCKED. |
| Authentication and authorization | 6.5 | Member gates and admin permissions tested. Admin login password-only while finance roles can refund (SEC-02 open). |
| Financial integrity | 8.5 | Ledger keys per purchase and refund; real Test Mode credit once and clawback once; audit 0 discrepancies. Detects, does not repair; C2 limits. |
| Concurrency protection | 8 | FinancialMySql 51 passed, 3 of 3 runs, separate processes, barriers, deadlock retry. Synthetic DB; indirect lock-wait proof. |
| Fraud prevention | 6 | Four anomaly rules, bounded signature-failure cap; monitoring only; alert review NOT TESTED. |
| Credential protection | 7.5 | Secret scans 0 (3 repos, builds, logs); test keys refused in production; https required. Webhook secret != key secret not enforced; production secret store NOT TESTED. |
| Failure recovery | 8 | 5-minute reconcile, daily sweep, orphan-lock release, replay; real refund settled without webhook. C2 rotation, C3 unproven. |
| Website payment reliability | 8 | Real Test Mode success / failure / cancel, resume after refresh, website suite 464/464. No production host or real webhook delivery. |
| Mobile payment reliability | 2 | Razorpay off on Android and iOS by design; no device test; Play enrolment and reporter missing; clean APK build fails (ENV-1). |
| Production readiness | 4 | Live Mode not configured; KYC, live keys, live webhook, MFA, TRUSTED_PROXIES, worker supervisor open; nothing committed or deployed. |

Verdicts:
- Payment integration, Test Mode website: **CONDITIONALLY READY** (condition: real Razorpay webhook delivery proven via tunnel + Dashboard entry, queue worker and scheduler running).
- Payment integration, Live Mode: **NOT READY**.
- Overall LUVZY release: **NOT READY** (unrelated blockers: Agora staging, release signing, legal text, phone testing; plus Live payments).
- The 9.5/10 target is **not met**: ratings are capped by owner decisions (SEC-02 MFA), blocked external verification (real webhook delivery, device, cross-model review) and disabled mobile payments. No PCI DSS compliance is claimed.

## 10. Rating methodology (2026-12-01)

The final hardening round rates three things separately. One combined score hides the difference between a Test Mode website
and a mobile billing path that is switched off.

**(a) Website Razorpay payment security.** Scope: the website Standard Checkout on `/wallet`, the wallet API it calls, the
Razorpay webhook, the payments monitoring and admin review workflow, and the scheduled reconciliation. Mobile billing is
OUT OF SCOPE for this rating, because mobile Razorpay is intentionally disabled on Android and iOS (both gates closed by
default, SEC-04). Evidence: sections 4 to 9 of this audit, the final hardening register
(`razorpay-security-issues.md`, section 4), the verification matrix (section 16) and the Test Mode record (section 7).

**(b) Mobile billing readiness.** Scope: the Android and iOS Razorpay paths. Status: NOT READY. Razorpay is off on both
platforms by design. Google Play alternative billing enrolment and the external transaction reporter are not done
(`payments:report-play-external-transactions` is not scheduled and not implemented), no physical device run has happened,
and the Flutter clean APK build fails on the missing `assets/video/` path (ENV-1).

**(c) Overall production readiness.** Scope: everything needed to take payments live and run the platform. Status: NOT READY.
Live Mode is not configured. The production checklist (`razorpay-production-checklist.md`, sections 1 to 20) is unchecked.
SEC-03 needs production verification through the real edge. SEC-02 needs the owner's rollout approval. The overall LUVZY
release also has unrelated blockers (Agora staging, release signing, legal text, phone testing; see `handoff.md`).

What changed from round 3: real provider-originated webhook delivery is PASS on Test Mode (REAL), admin MFA and step-up are in
code, and the fraud controls and discrepancy workflow are in code. The mobile billing status is unchanged: still disabled and NOT READY.

Final ratings: filled by the lead after the final judge (round 4).
