# Razorpay security issues register (2026-12-01)

Source: the findings registry for this audit round. Companion to [razorpay-security-audit.md](razorpay-security-audit.md).

Status vocabulary: `PASS`, `FIXED AND VERIFIED`, `FAIL`, `BLOCKED`, `NOT TESTED`, `OUT OF SCOPE`, `OPEN (owner decision)`,
`OPEN (deployment)`, `FIXED` (fix in code, no separate verification recorded).

Independent review column:

- `Independent re-review PASS`: the registry marks the item FIXED AND VERIFIED.
- `Independent re-review PASS (round A/B)`: confirmed by a separate reviewer after the fix round named.
- `Not stated`: the registry records no independent review for this item.

**Fix rounds (confirmed by the lead).** Fix round A (2026-12-01) fixed SEC-01, SEC-05 (both bounds) and HARD-1, tested in
`RazorpayOrderExpiryTest`. Fix round B fixed R-M1, R-L1, R-L3, N-01 (SEC-05 `from`-only gap), N-02, N-03, N-04, N-05 and N-06,
tested in `RazorpayFixRoundBTest`; SEC-01 got its N-05 extension (package change expires open orders) in round B. Both rounds were
re-reviewed independently: round A by the reviewer and the security re-review, round B by a separate reviewer (PASS, 3 low edge cases
fixed in round C, see B-L1..B-L3).

## 1. Integration review (2026-11-30)

| ID | Sev | Component | Root cause and impact | Fix | Regression test | Verification | Independent review | Remaining limitation |
|---|---|---|---|---|---|---|---|---|
| RZP-R1 | high | Webhook processor, mode check | Unusable credentials made mode null, so events were finalized as `mode_mismatch`. Refunds and disputes were lost. | Throw `PaymentsNotConfigured` (retry). A real mismatch is stored unprocessed and replayable. | RazorpayReviewFixesTest | FIXED AND VERIFIED | Independent re-review PASS | None recorded. |
| RZP-R2 | medium | `captureWhileUncredited` | Capture and credit ran in separate transactions. A second authorized payment could be captured without credit. | Capture and credit in one locked transaction. Lost-capture re-fetch under lock (L1). | RazorpayReviewFixesTest; MySQL two-authorized race (11/11) | FIXED AND VERIFIED | Independent re-review PASS | None recorded. |
| RZP-R3 | medium | Webhook job, requeue | Duplicate jobs and attempt inflation. | `ShouldBeUnique` (`uniqueFor` 28800), replay resets attempts, requeue filters. | RazorpayReviewFixesTest | FIXED AND VERIFIED | Independent re-review PASS | None recorded. |
| RZP-R4 | medium | Reconcile bookkeeping | `updated_at` bump hid the stuck-processing monitor. | Base-table update; monitor on `created_at`. | RazorpayReviewFixesTest | FIXED AND VERIFIED | Independent re-review PASS | None recorded. |
| RZP-R5..R7 | low | Expired to failed regression, null-mode reconcile, run budget | Regression and budget gaps. | Fixed. | RazorpayReviewFixesTest | FIXED AND VERIFIED | Independent re-review PASS | None recorded. |
| RZP-S1 | medium | `RazorpayClient` | Test mode allowed in production. | Refused unless `RAZORPAY_ALLOW_TEST_IN_PRODUCTION`. | RazorpayConfigurationTest | FIXED AND VERIFIED | Independent re-review PASS | Owner must keep the flag unset in real production. |
| RZP-S2 | low | Webhook dedupe | Dedupe on header only. | Unique key on (provider, body_sha256). | RazorpayReviewFixesTest | FIXED AND VERIFIED | Independent re-review PASS | None recorded. |
| RZP-S3 | low | Play token | Token decrypted inside the credit transaction. | Raw attribute check; `$hidden`. | RazorpayReviewFixesTest | FIXED AND VERIFIED | Independent re-review PASS | None recorded. |
| RZP-L1..L4 | low | Lost-capture refetch, `uniqueFor` span, replay unique-lock release, body-hash unique index | Edge cases in the R-series fixes. | Fixed. | RazorpayReviewFixesTest | FIXED AND VERIFIED | Independent re-review PASS | None recorded. |

## 2. Security round (2026-12-01)

> Status note (final hardening round): the SEC-02, SEC-03 and SEC-04 rows below are the status at the end of the security round.
> Section 4 supersedes them.

| ID | Sev | Component | Root cause and impact | Fix | Regression test | Verification | Independent review | Remaining limitation |
|---|---|---|---|---|---|---|---|---|
| G1 | high (reliability and financial) | Refund lifecycle | Refund status settled only by `refund.*` webhooks. A missed webhook meant the refund was never applied and coins were not clawed back. | `RefundSettlementService` shared by webhook and reconciliation. `reconcileRefund` uses `GET /payments/{pid}/refunds[/{rid}]`. | RazorpayHardeningGapsTest; real Test Mode refund settled without webhook | FIXED AND VERIFIED | Independent re-review PASS | Covers admin-initiated refunds (local rows) via the 5-minute reconcile; Dashboard refunds and disputes are covered by the J1 daily sweep (180-day window). |
| G2 | medium | Webhook | No request-size limit. | 413 above `RAZORPAY_WEBHOOK_MAX_BYTES` (256 KB), before HMAC. | RazorpayHardeningGapsTest; local real-stack 413 | FIXED AND VERIFIED | Independent re-review PASS | Also cap at nginx (see checklist). |
| G3 | low | Webhook | No strict payload shape. Throttle of 120/min could 429 Razorpay bursts. | 400 on missing `event` or `payload` after signature. Throttle 600/min. | RazorpayHardeningGapsTest; real-stack 400 | FIXED AND VERIFIED | Independent re-review PASS | Throttle keys on client IP; see SEC-03. |
| G4 | medium | Reconciliation | No payment, ledger and wallet consistency check. | `payments:audit-consistency` (read-only, daily 02:40); admin card. | RazorpayHardeningGapsTest; real stack 0 discrepancies | FIXED AND VERIFIED | Independent re-review PASS | Detects, does not repair. |
| G5 | medium | Fraud monitoring | No anomaly detection. | `payments:detect-anomalies` (hourly). Rules: `failed_orders_24h`, `orders_1h`, `credited_amount_24h`, `signature_failures_1h`. Admin alerts. | RazorpayHardeningGapsTest | FIXED AND VERIFIED | Independent re-review PASS | Monitoring only. Nothing is blocked. |
| G6 | low | Logging | No sanitized payment security log. | `payments` channel (daily, 30 days), via allow-listed `PaymentSecurityLog`. | RazorpayHardeningGapsTest | FIXED AND VERIFIED | Independent re-review PASS | None recorded. |
| G7 | low | Concurrency | No deadlock retry. | `DB::transaction` with `attempts: 3` on non-HTTP money transactions. | RazorpayDeadlockRetryTest | FIXED AND VERIFIED | Independent re-review PASS | Retry only on deadlock, not on other errors. |
| G8 | low | Website | Refresh during confirmation lost polling. | Resume newest processing order (under 30 min). Expired treated as final. | tests/wallet.test.tsx | FIXED AND VERIFIED | Independent re-review PASS | Resume window is 30 min. |
| SEC-01 | medium | Orders | Expired or stale order replay returned a payable checkout at the old price after a package was disabled. | 409 `order_expired`. Stale check in `checkoutPayload`. Never capture on a stale order. Captured-after-expiry is credited with a pinned admin alert (after commit). Deactivating or repricing a package expires open orders (N-05). | RazorpayOrderExpiryTest; RazorpayFixRoundBTest | FIXED AND VERIFIED | Independent re-review PASS (round B) | Razorpay keeps an uncaptured authorization until its own window ends (see SEC-06 residual in checklist). |
| SEC-02 | medium | Admin auth | Admin login is password only. Finance roles can refund and adjust wallets. | None yet. | None | OPEN (owner decision) | Not applicable | Owner to decide MFA and step-up re-auth for finance roles. Required before live. |
| SEC-03 | low | Webhook throttle | Per-IP throttle is shared behind a proxy without `TRUSTED_PROXIES`. | Deployment requirement documented. | None | OPEN (deployment) | Not applicable | Set `TRUSTED_PROXIES` to the exact proxy IP or CIDR. Never `*`. |
| SEC-04 | low | Platform gating | `X-Client-Platform` is client-declared, so a bearer client can claim `ios`. | Documented. Both mobile platforms disabled. Bind platform at token issuance before enabling iOS. | RazorpayMatrixTest (header spoof cases return 403) | OPEN (accepted while disabled) | Not applicable | Not a security boundary. Must be fixed before enabling iOS. |
| SEC-05 (N-01) | low | Admin wallets | Unbounded date range could exhaust memory. | 366-day bound on the effective range. Minimum date 2020-01-01. Invalid date returns 422. | RazorpayOrderExpiryTest; RazorpayFixRoundBTest | FIXED AND VERIFIED | Independent re-review PASS (round B) | None recorded. |
| HARD-1 | low | Config | `http` base URL possible in production. | `https` required in production. | RazorpayOrderExpiryTest | FIXED AND VERIFIED | Independent re-review PASS | None recorded. |
| R-M1 | medium | Reconciliation | `EXPIRED` orders were never reconciled, though SEC-01 can expire an order with a live payment. | `EXPIRED` (30 days) included in scheduled reconcile. | RazorpayFixRoundBTest | FIXED AND VERIFIED | Independent re-review PASS (round B) | Expired lookups are bounded by `--limit` and `--budget`. |
| R-L1 | low | Alerts | Alert inside credit transaction could roll back the credit. False positives. No purchase id. | After-commit try/catch. Payment `created_at`. `coin_purchase_id` (migration `2026_12_01_000002`). | RazorpayFixRoundBTest | FIXED AND VERIFIED | Independent re-review PASS (round B) | None recorded. |
| R-L3 | low | Audit | Duplicate payments counted as a permanent discrepancy. | Informational. Excluded from total and exit code. | RazorpayHardeningGapsTest (assertions updated) | FIXED AND VERIFIED | Independent re-review PASS | Still needs manual refund review. |
| N-02 | low | Webhook | Global `TrimStrings` and `ConvertEmptyStringsToNull` decoded the body before the 413 cap. | Webhook path exempted. | RazorpayFixRoundBTest | FIXED AND VERIFIED | Independent re-review PASS (round B) | None recorded. |
| N-03 | low | Monitoring | Signature-failure rows and logs unbounded. | Per-user hourly cap. | RazorpayFixRoundBTest | FIXED AND VERIFIED | Independent re-review PASS (round B) | None recorded. |
| N-04 | low | Admin alerts | Noisy alerts could push captured-after-expiry off the page. | Pinned section and per-rule counts. | RazorpayFixRoundBTest | FIXED AND VERIFIED | Independent re-review PASS (round B) | None recorded. |
| N-06 | low | Docs | Known limitations undocumented. | `docs/razorpay-integration.md` section 12. | None (docs) | FIXED | Not stated | Keep section 12 current. |
| N-05 | low | Orders / admin packages | Open orders stayed payable after their package was disabled or repriced. | Package deactivate or term change expires open uncredited orders under row locks, with an audit entry. | RazorpayFixRoundBTest | FIXED AND VERIFIED | Independent re-review PASS (round B) | Razorpay Dashboard manual capture still recommended (section 12). |
| B-L1 | low | Orders | A slow gateway response could set an order back to CREATED after an admin package change expired it. | Order id attached but EXPIRED kept; createOrder answers 409 `order_expired`. | RazorpayOrderExpiryTest | FIXED AND VERIFIED | Lead verified; covered by the final judge | None. |
| B-L2 | low | Alerts | A member cancel on an EXPIRED order bumped `updated_at` and could hide a captured-after-expiry alert. | `recordClientFailure` leaves EXPIRED rows untouched. | RazorpayOrderExpiryTest | FIXED AND VERIFIED | Lead verified; covered by the final judge | A dedicated `expired_at` column would be cleaner. |
| B-L3 | low | Reconciliation logs | `expired_not_captured` was logged on every 5-minute pass. | Logged only when the order newly expires. | RazorpayOrderExpiryTest | FIXED AND VERIFIED | Lead verified; covered by the final judge | None. |
| J1 | medium | Refund/dispute recovery | Refunds issued outside the admin UI (Razorpay Dashboard) and disputes were only applied by webhooks; a lost webhook meant no clawback or hold, and the audit could not see it. | Daily `payments:sweep-razorpay-refunds-disputes` (refunds via GET /payments/{id}/refunds, disputes via GET /disputes) through the shared RefundSettlementService / new DisputeSettlementService; admin Reconcile now sweeps the purchase's refunds. | RazorpayFixRoundDTest; REAL test-mode sweep run (6 purchases checked, refund #10 not re-applied, disputes endpoint read) | FIXED AND VERIFIED | Re-judge | Window 180 days; >100 refunds per payment only partly read. C2: the refund pass checks up to 100 purchases per daily run, rotating, so each credited purchase is rechecked about every N/100 days (N = credited purchases in the window). The dispute pass shares the 240 s budget and is skipped when refunds use it. C3: a non-empty dispute list shape is unproven against the real API. |
| J2 | low | Alerts | Webhook path dropped payment `created_at`, so captured_after_expiry fell back to now(). | `created_at` kept in the stored payload (payment, refund, dispute). | RazorpayFixRoundDTest (signed webhook) | FIXED AND VERIFIED | Re-judge | None. |
| J3 | low | Webhook re-queue | An orphaned unique job lock could drop re-queues for up to 8 h. | Events idle > 2 h have their lock released before re-dispatch (shared `redispatch`). | RazorpayFixRoundDTest | FIXED AND VERIFIED | Re-judge | C1: while the worker is down, an event is re-dispatched at most once every 2 hours (the orphaned-lock release sets `updated_at` to now), not on every 5-minute run. |
| J4 | low | Code style | Pint failed on two test files. | Formatted; `pint --dirty --test` passes. | pint | FIXED AND VERIFIED | Re-judge | None. |
| J5 | low | Razorpay client | REAL test-mode GET /disputes returned `{"entity":"collection","has_more":false}` without `items`; the client treated it as an error (found only by the real-API run, not by fakes). | Shared `collectionItems()` treats an empty collection without `items` as an empty list; anything else still errors. | RazorpayFixRoundDTest empty-collection test; real sweep exit 0 | FIXED AND VERIFIED | Re-judge | None. |
| SO-1 | process | Review | Cross-model second opinion not obtained. OpenCode free models timed out twice. Codex not installed. | None. | None | BLOCKED | Not applicable | Re-run when a second model is available. |
| ENV-1 | info | Flutter | `pubspec.yaml:33` declares a missing `assets/video/`. Clean APK build fails. | None in scope. | None | OUT OF SCOPE (reported) | Not applicable | Pre-existing. Unrelated to Razorpay. |
| ENV-2 | info | Tests | `DemoMembersSeederTest` Windows fake-disk flake. `QaStoriesVisibilityTest` `php as jpg` finfo failure (AUD-023). | None. `AUD-023` left unmodified. | None | OUT OF SCOPE | Not applicable | Pre-existing. Unrelated to Razorpay. |

## 3. Counts (reconciled by the lead)

Security audit round (2026-12-01), counted row by row (excluding ENV-1, ENV-2, SO-1 and the integration-review items in section 1):

- Critical: 0.
- High: 1 (G1, reliability/financial). Open: 0.
- Medium: 7 (G2, G4, G5, SEC-01, SEC-02, R-M1, J1). Open: 1 (SEC-02, owner decision).
- Low: 22 (G3, G6, G7, G8, SEC-03, SEC-04, SEC-05/N-01, HARD-1, R-L1, R-L3, N-02, N-03, N-04, N-05, N-06, B-L1, B-L2, B-L3, J2, J3, J4, J5). Open: 2 (SEC-03 deployment, SEC-04 accepted while mobile is disabled).
- Fixed this round: 27 of 30 (26 fixed and verified by regression tests; N-06 is a docs fix checked by the judge). Open: 3 (all owner or deployment decisions, none critical or high).

## 4. Final hardening round (2026-12-01)

Scope: SEC-02, SEC-03, SEC-04, the fraud controls, the payment discrepancy workflow, the real webhook evidence, one process
incident and SO-1. Code is uncommitted unless a commit hash is listed. Commit hashes: `<COMMIT_PENDING>` (filled by the lead).
Baseline pushed before this round: backend `d8df96d`, `e16e8dc`, `d1702c8`; website `9ee4c6b`; app `544fe07`.

### 4.1 Findings

| ID | Sev | Component | Root cause and impact | Fix | Regression test | Verification | Independent review | Remaining limitation |
|---|---|---|---|---|---|---|---|---|
| SEC-02 | medium | Admin authentication | Admin sign-in was password only. Finance roles could refund and adjust wallets. | Mandatory TOTP for every administrator (`pragmarx/google2fa` 9.1, `bacon-qr-code` 3.1). Secret encrypted at rest. Ten recovery codes, stored only as keyed hashes, single use. Per-administrator-and-IP and IP-independent attempt limits with escalating lockout (24 h cap). Replay prevention. Enrolment secret bound to the browser session. Step-up `admin.mfa.recent` (10 min) on money, configuration, export, role, MFA-reset and payout-details routes. Inertia history encrypted and `no-store` on sensitive responses. Reset hierarchy, CLI reset and unlock. Enforcement can be switched off only in `local` and `testing`. `security:check-deployment` checks it. | `AdminMfaTest`, `AdminStepUpCompletenessTest`, `DeploymentSecurityCheckTest` | FIXED AND VERIFIED | Security re-review PASS. Correctness re-review PASS (2 medium, 3 low, all fixed; see 4.2). | Trust on first use at first enrolment and after a reset (documented in `docs/admin-mfa.md`). A password holder can lock out MFA for a while (lift with `admin:mfa-unlock`). Alerts are log lines and audit rows only; there is no email or in-app channel. |
| SEC-03 | low | Trusted proxies, payment throttles | Per-IP limits were shared behind a proxy without `TRUSTED_PROXIES`. A client could rotate `X-Forwarded-For` to dodge limits when the peer was untrusted. | `TRUSTED_PROXIES` takes exact IPs or CIDRs only. `*`, `**`, `REMOTE_ADDR` and `/0` are ignored. Production logs a critical entry. `TRUSTED_PROXIES_ALLOW_ALL=true` is the explicit, warned opt-in. Payment limiters key on member id, and on member plus resolved IP (`wallet-order`, `wallet-verify`, `wallet-failure`). Webhook throttle is IP-only, 600/min. `security:check-deployment` reports bad entries. | `PaymentProxyThrottleTest`, `DeploymentSecurityCheckTest` | FIXED IN CODE. PRODUCTION VERIFICATION PENDING. | Not stated. | No real proxy or load balancer has been exercised. After deploy, send a request through the real edge with a forged `X-Forwarded-For` and confirm the limiter still counts the real client (operator guide 12.1). |
| SEC-04 | low | Client platform gating | `X-Client-Platform` is client-declared, so a bearer client could claim `ios`. | Token versus session decides the channel. Every bearer-token request is one app channel. It needs the Android gate (enabled and Play alternative billing enrolled) AND the iOS gate, whatever the header says (`RazorpayClient::unavailableReason`). The header is informational only. Mobile Razorpay stays disabled. | `RazorpayMatrixTest` (header spoof cases, including the no-widening cases) | FIXED | Not stated. | The app channel is not bound to a device attestation. Play Integrity (Android) and App Attest (iOS) bound to the token are a future workstream, required before enabling either mobile platform. |
| FRAUD-1 | medium | Member order restrictions | No temporary pause after repeated high-risk events. | `PaymentRestrictionService`: a restriction pauses NEW coin orders (`429`, `payments_paused`) for a cooldown. Rules: `signature_failures` (ON, threshold 5), `order_burst` (ON, threshold 15), `failed_payments` (OFF by default, threshold 8). Restrictions never block verify, webhook credit, spending or an existing order. Admins lift a restriction with a reason. | `PaymentFraudControlsTest` | FIXED AND VERIFIED | See 4.2. | Pauses are reversible by an admin. Thresholds are set by config. |
| FRAUD-2 | medium | Monitoring alerts | Recharge frequency, spend after a large credit, repeated refunds and disputes, and unusual admin adjustments were not visible. | New alerts, all monitoring only: recharge frequency (24 h); spend right after a large credit (`RAZORPAY_FRAUD_SPEND_*`); refunds and disputes in 90 days, counted from Razorpay Dashboard refunds as well as admin refunds; admin adjustment volume and single large adjustment. Each alert names the acting admin where one exists. | `PaymentFraudControlsTest` | FIXED AND VERIFIED | See 4.2. | Alerts block nothing. Admin review of a live alert is not yet exercised. |
| FRAUD-3 | medium | Admin review workflow | Alerts, restrictions and discrepancies had no state, no owner action and no audit trail. | Alerts: acknowledge and resolve. Restrictions: lift. Discrepancies: acknowledge, resolve, repair. Each action needs its permission, a recent MFA check (`admin.mfa.recent`), and writes an audit entry. | `PaymentFraudControlsTest` (`test_every_review_action_route_needs_a_recent_mfa_check`), `PaymentDiscrepancyWorkflowTest` | FIXED AND VERIFIED | See 4.2. | Review dialogs and the payout-details page were not exercised in the browser (no data). |
| DISC-1 | medium | Payment consistency findings | Ledger, purchase and wallet mismatches were only logged, so nobody had a record to act on. | `payment_discrepancies` table. Statuses `open`, `acknowledged`, `resolved`, `cleared_by_audit`, `repaired`, with history. The consistency audit upserts findings and marks gone ones `cleared_by_audit` without touching money. | `PaymentDiscrepancyWorkflowTest` | FIXED AND VERIFIED | See 4.2. | Detects and records. Repair is limited (DISC-2). |
| DISC-2 | medium | Controlled repair | A repair could double-credit or re-credit a refunded purchase. | `PaymentRepairService` repairs only two classes: a purchase marked credited with no ledger credit (posted with ledger key `coin-purchase:{id}`), and a purchase Razorpay shows as captured but never credited (through the normal gateway-verified settlement). Step-up, audit before and after, idempotent. A refunded or disputed purchase stops at `manual_review`. A wallet balance that differs from its ledger is never repaired. | `PaymentDiscrepancyWorkflowTest` | FIXED AND VERIFIED | See 4.2. | Wallet balance mismatches need investigation and a note. |
| INC-1 | process | Dev database | A tester ran `migrate:rollback --step=12` and `migrate` against the dev database `luvzy_db` by mistake, despite instructions (env mapping error). | Lead impact check: the rollback dropped only `call_minute_reversals`, which was empty. The pre-change backup has 0 rows in that table. The 12 pending migrations are applied in batch 2 (planned after the backup). | None (process) | No data loss. Backup: `C:\Users\user\.luvzy\backups\luvzy_db-before-razorpay-mfa-20261201-111225.sql` (67 tables). | Not applicable | Tester briefs must pass the synthetic database as explicit `DB_*` overrides and abort when the resolved database name is not `luvzy_financial_test_*`. |
| SO-1 | process | Second model review | Windows handoff had no cross-model review. | Codex reviewed committed `a9c035e` against `d1702c8` on macOS, following `codex-review-handoff.md`. | Five medium findings CR-1–CR-5 were reproduced or source-confirmed, fixed, and covered by focused SQLite and independent-process MySQL tests. Independent GitHub Actions [run 46713432085](https://github.com/developeredison77-a11y/luvzy-backend/actions/runs/46713432085) passed 60/1,336 with zero skips. | FIXED AND VERIFIED for bounded findings; independent final judge PASS | Independent Codex security specialist and reviewer found no new high/critical issue in the final diff; prior judge found no code defect. | Keep Live Mode and overall release readiness separate from the closed independent MySQL runtime condition. |

## 5. Codex macOS continuation findings (2026-12-01)

| ID | Severity | Status | Finding | Evidence and required correction |
|---|---|---|---|---|
| CR-1 | medium, financial protection | FIXED AND VERIFIED | Refund shortfall or dispute state could commit before host hold/buyer pause. | `RefundSettlementService` and `DisputeSettlementService` now coordinate the protected state in one transaction with sorted user locks. Five formerly RED `RazorpayHostProtectionAtomicityTest` cases pass. |
| CR-2 | medium, financial attribution | FIXED AND VERIFIED | A call created before recharge but billed afterward was omitted from host attribution. | `EarningsHoldService` uses unreversed post-purchase call-minute ledger debit postings with legacy fallback. Two formerly RED attribution cases pass. |
| CR-3 | medium, financial spending gate | FIXED AND VERIFIED | An active call could charge after a concurrent dispute committed a spending pause. | Call services lock sorted participants before financial rows and use a current pause read. Two independent-process MySQL dispute/call commit-order tests pass. |
| CR-4 | medium, financial spending gate | FIXED AND VERIFIED | Chargeable chat send, package purchase and Spotlight booking could spend after a dispute committed because their pause reads used an older MySQL snapshot. | Three scenarios were RED before the fix; six independent-process MySQL cases now pass, including three with an established outer `REPEATABLE READ` snapshot. Participant/buyer locks precede financial rows and current locking pause reads gate new charges. An existing purchased chat allowance and idempotent replay remain usable while paused (`ChatPayPerUseTest`). |
| CR-5 | medium, dispute isolation | FIXED AND VERIFIED | A duplicate noncrediting payment's `won` dispute could overwrite an unresolved canonical payment dispute and resume buyer spending. | `DisputeSettlementService` returns `dispute_of_other_payment` before canonical mutation. Direct service matrix: 24 status/sweep combinations, 144 assertions, preserving open/lost canonical disputes. Webhook persistence has prior coverage but this exact duplicate-dispute combination was not replayed through a real provider callback. |

These findings did not establish an unauthorized external payment or direct credential bypass. The focused fixes passed the lead-run isolated MySQL suite (60 tests/1,336 assertions on the combined tree) and independent GitHub Actions run 46713432085 (60/1,336 on committed code). The complete lead-run backend SQLite suite passed 1,532/25,508. Independent final judge returned PASS for scoped Test Mode financial hardening; no updated 9.5/10 score is assigned at this checkpoint. A future caller that wraps `withProtectedPurchase()` in an older outer MySQL snapshot could miss a newly committed recipient; current inspected webhook and reconciliation callers do not do that. Track this as a design caveat, not a confirmed reachable vulnerability.

### 4.2 Review findings closed in this round

The correctness and security reviews found these. The checkpoint records each as fixed. The per-item re-check is not recorded separately.

| ID | Sev | Problem | Fix |
|---|---|---|---|
| M1 | medium | Brute force across IP addresses: rotating IPs multiplied the per-IP attempt budget. | Per-administrator limit that ignores the IP, with escalating lockout. |
| M2 | medium | Payout-details lookup had no step-up. | `admin.mfa.recent` and `admin.no-store` on the route. |
| N1 | medium | The enrolment secret could be disclosed on repeated setup views. | Secret kept in the session and written to the administrator only on the first valid code. Every setup view audited. |
| L1 to L7 | low | Seven low findings from the correctness and security re-reviews. | All fixed. The checkpoint does not itemise them; see the review records. |
| N2, N3 | low | Two low findings from the verification round. | Fixed. |
| L-a, L-b | low | Two low findings from the round review. | Fixed. |
| Repair HIGH | high | A repair could re-credit a refunded purchase whose ledger credit was missing. | Refunded or disputed purchases stop at `manual_review`. Covered by `test_repair_never_credits_a_refunded_or_disputed_purchase_whose_ledger_credit_is_missing`. |
| Others (fraud, review) | low | Spend-alert deduplication, discrepancy reopen semantics, cross-rule lift baseline, alert pruning and visibility, refund time, NULL unique key replaced by `subject_key`, failed-repair audit. | Fixed. Covered by `PaymentFraudControlsTest` and `PaymentDiscrepancyWorkflowTest`. |

### 4.3 Real webhook delivery

Razorpay Test Mode webhook delivery is PASS (REAL, provider-originated). Details and evidence are in
[razorpay-test-mode-verification.md](razorpay-test-mode-verification.md), section 7.

### 4.4 Open items and counts

This subsection records the earlier Windows round and is superseded for SO-1 and CR-1–CR-5 by section 5 above. The lead-run complete backend SQLite and website suites passed; the independent committed-code MySQL CI suite passed. Current external gates include macOS zrok account enable if a new provider callback is desired, and deployment-dependent checks. Live Mode, mobile billing and the overall LUVZY release remain NOT READY.

- Open after this round: SEC-02 residuals (documented, not decided), SEC-03 production verification pending, SEC-04 accepted
  while mobile Razorpay is disabled, SO-1 BLOCKED.
- Real webhook delivery: PASS (REAL). Live Mode: NOT READY. Overall release: NOT READY.
- Counts are not reconciled here. The lead reconciles them after the final judge (round 4).
