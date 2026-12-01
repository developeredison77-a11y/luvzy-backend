# Razorpay verification matrix (owner audit sections 3 to 15)

Companion to [razorpay-security-audit.md](razorpay-security-audit.md) and [razorpay-security-issues.md](razorpay-security-issues.md).

Status: `PASS`, `FIXED AND VERIFIED`, `FAIL`, `BLOCKED`, `NOT TESTED`, `OUT OF SCOPE`, `OPEN (owner decision)`, `OPEN (deployment)`.
Evidence names are test classes that exist under `luvzy-backend/tests/Feature`, or command results from the registry.
Citations verified by grep on 2026-12-01.

## Section 3: amount integrity

| Requirement | Status | Evidence |
|---|---|---|
| Client cannot set price, coins, currency or user id | PASS | `RazorpayCoinPurchaseTest`, `RazorpayMatrixTest`; server snapshots package (operator guide 1). |
| Order amount equals package snapshot in integer paise | PASS | `RazorpayCoinPurchaseTest`; order create flow. |
| Currency guard (`RAZORPAY_CURRENCY`) | PASS | `RazorpayConfigurationTest`. |
| Verify requires matching amount and currency from Razorpay fetch | PASS | `RazorpayReviewFixesTest`, `RazorpayCoinPurchaseTest`. |
| Stale or expired order cannot be paid at old price | FIXED AND VERIFIED | SEC-01: `RazorpayOrderExpiryTest`, `RazorpayFixRoundBTest` (round B, independently re-reviewed). |

## Section 4: verification (checkout signature and server fetch)

| Requirement | Status | Evidence |
|---|---|---|
| Checkout signature HMAC-SHA256, constant-time compare | PASS | `RazorpayCoinPurchaseTest`, `RazorpayConfigurationTest`. |
| Bad signature returns 422 and credits nothing | PASS | `RazorpayCoinPurchaseTest::test_verify_with_a_bad_signature_is_rejected_without_credit_or_gateway_calls` (line 231); `QaAdversarialTest::test_verify_with_a_forged_signature_is_422_and_does_not_credit` (line 82); real Test Mode failure path (order #11). |
| Server fetches payment before credit | PASS | Real Test Mode orders #10, #13, #27, #28 (fetch, capture, credit once). |
| Authorized (not captured) payment is captured only on uncredited order | PASS | `RazorpayReviewFixesTest` (R2, L1); MySQL two-authorized race 11/11. |
| Verify returns 202 while not captured, client keeps polling | PASS | `RazorpayCoinPurchaseTest::test_verify_returns_202_while_the_payment_is_not_captured_or_the_gateway_is_unreachable` (line 261); operator guide section 3. |

## Section 5: webhook

| Requirement | Status | Evidence |
|---|---|---|
| Signature checked on raw body before JSON work | PASS | `RazorpayWebhookQueueTest`, `RazorpayHardeningGapsTest`. Local simulated delivery: tampered body 400, not stored. |
| Body size cap (413) before HMAC | FIXED AND VERIFIED | G2: `RazorpayHardeningGapsTest`; local real-stack 413. |
| Strict payload shape (400) | FIXED AND VERIFIED | G3: `RazorpayHardeningGapsTest`; real-stack 400. |
| Fast 200 ack, work in queued job | PASS | `RazorpayWebhookQueueTest`; `ProcessRazorpayWebhookEvent` (`uniqueFor` 28800). |
| Stored fields minimal (no card, bank, contact, wallet, notes data) | PASS | Operator guide 7.1; `RazorpayWebhookQueueTest`. |
| Throttle does not 429 Razorpay bursts | FIXED AND VERIFIED | G3: 600/min. |
| Real Razorpay delivery reaches the server | BLOCKED | Needs zrok tunnel and Dashboard webhook (see test-mode record). |
| Mode mismatch not silently finalized | FIXED AND VERIFIED | RZP-R1: `RazorpayReviewFixesTest`. |

## Section 6: duplicates and replay

| Requirement | Status | Evidence |
|---|---|---|
| Dedupe by event id and by body hash | FIXED AND VERIFIED | RZP-S2 and L4 unique `(provider, body_sha256)`: `RazorpayReviewFixesTest`. Simulated: same body, new id, 1 ledger entry. |
| Duplicate webhook credits once | PASS | Simulated: `payment.captured` + `order.paid` + duplicate gives one credit (test-mode record). |
| Replay cannot credit or claw back twice | FIXED AND VERIFIED | RZP-L3 and ledger keys: `RazorpayReviewFixesTest`, `RazorpayWebhookQueueTest`. |
| Duplicate jobs do not inflate attempts | FIXED AND VERIFIED | RZP-R3: `RazorpayReviewFixesTest`. |
| Concurrent verify and webhook credit once | PASS | MySQL suite: `FinancialMySqlRazorpayContentionTest`, `FinancialMySqlRazorpayConcurrencyTest` (see concurrency record). |

## Section 7: wallet integrity

| Requirement | Status | Evidence |
|---|---|---|
| Credit is a single ledger entry per purchase | PASS | Ledger key `coin-purchase:{id}`; real Test Mode orders credited once. |
| Refund clawback once (`coin-purchase:{id}:refund:{refund_id}`) | PASS | Real Test Mode refund on order #10: 840 to 790, rerun idempotent. |
| Wallet never negative; shortfall recorded, hosts held | PASS | MySQL "never go negative" tests in `FinancialMySqlRazorpayContentionTest`; shortfall and hold per operator guide 9.1 (`RazorpayMatrixTest.php:301`). |
| Ledger and wallet reconcile | PASS | `payments:audit-consistency`: 0 discrepancies (real stack). |
| Existing ledger rows never edited | PASS | Design rule; operator guide 9.1. |
| Deadlock retry on money transactions | FIXED AND VERIFIED | G7: `RazorpayDeadlockRetryTest`. |

## Section 8: authentication and authorization

| Requirement | Status | Evidence |
|---|---|---|
| Member routes require auth, active and verified | PASS | `WalletApiTest.php:25` (auth), `ActiveMemberMiddlewareTest.php:35` (active), `MemberVerificationGateTest.php:87` (verified, wallet route); operator guide 3. |
| Order not owned by caller returns 404 | PASS | `QaAdversarialTest::test_verify_for_an_order_the_user_does_not_own_is_404_and_never_reaches_razorpay` (line 65). |
| Admin actions need permissions (`payments.view`, `payments.refund`, `payments.reconcile`, `exports.create`) | PASS | `AdminRazorpayOpsTest.php:64`; operator guide 3. |
| Admin login uses MFA and step-up for finance roles | OPEN (owner decision) | SEC-02. Password only. |
| Platform header spoof rejected for disabled platforms | PASS | `RazorpayMatrixTest` (403 cases). |
| Platform cannot be trusted as a security boundary | OPEN (accepted while disabled) | SEC-04. |
| Webhook route not behind session or CSRF; authenticated by signature | PASS | Operator guide 3; `RazorpayWebhookQueueTest`. |

## Section 9: application security hardening

| Requirement | Status | Evidence |
|---|---|---|
| Webhook body size cap | FIXED AND VERIFIED | G2; N-02 (global trim exempted for webhook). |
| Admin date range bounded | FIXED AND VERIFIED | SEC-05: `RazorpayOrderExpiryTest`, `RazorpayFixRoundBTest` (round B). |
| Production requires https base URL | FIXED AND VERIFIED | HARD-1: `RazorpayOrderExpiryTest`. |
| Test keys refused in production unless opted in | FIXED AND VERIFIED | RZP-S1: `RazorpayConfigurationTest`. |
| Trusted proxies configured, never `*` | OPEN (deployment) | SEC-03. Requires host config. |
| Monitoring bounded (per-user signature-failure cap) | FIXED AND VERIFIED | N-03: `RazorpayFixRoundBTest` (round B). |
| Payment security log without payloads or secrets | FIXED AND VERIFIED | G6: `RazorpayHardeningGapsTest`. |
| Composer and pnpm production audit | PASS | `composer audit` no advisories; `pnpm audit --prod` no known vulnerabilities. |

## Section 10: secrets

| Requirement | Status | Evidence |
|---|---|---|
| No key id, key secret or webhook secret in git history (3 repos) | PASS | Registry secret scan, 0 matches. |
| No secret in website dist, admin build, app build, storage logs | PASS | Registry secret scan, 0 matches. |
| Admin HTML has no `rzp_test_` string | PASS | Registry, admin HTML check. |
| Key secret never logged; client never receives it | PASS | `RazorpayClient` behavior; `RazorpayConfigurationTest`. |
| Webhook secret differs from key secret | NOT TESTED | Operator requirement (Razorpay docs); not enforced in code. |
| Production secret storage (host secret store) | NOT TESTED | Owner to confirm on the production host. |
| Live keys and live webhook secret separate from test | NOT TESTED | Live Mode not configured. Owner step. |

## Section 11: refunds and disputes

| Requirement | Status | Evidence |
|---|---|---|
| Reserve refund before gateway call | PASS | `Admin/AdminPaymentsTest.php:262` (pending refund reserves its amount), `RazorpayHardeningGapsTest`, `CoinPurchaseRefundService` (operator guide 9.1). |
| Retry does not create a second Razorpay refund (`X-Refund-Idempotency`, notes) | PASS | Operator guide 9.1; refund flow in Test Mode. |
| `refund.processed` is the only clawback path from webhook; reconciliation applies the same | FIXED AND VERIFIED | G1: `RazorpayHardeningGapsTest`; real refund settled without webhook. |
| `refund.failed` releases reservation, coins untouched | PASS | `RazorpayHardeningGapsTest`. |
| Late refund webhook after reconciliation is a no-op | PASS | G1; `RazorpayHardeningGapsTest.php:76`. |
| Dispute holds pause spending and hold hosts | PASS | `MoneyHardeningTest.php:74`, `PaymentWebhookHardeningTest.php:372` (no coin movement), `RazorpayFixRoundDTest.php:186`; `EarningsHoldService`. |
| Late dispute event never reopens a decided dispute | PASS | Operator guide 9.2; `RazorpayWebhookQueueTest.php:277`, `RazorpayFixRoundDTest.php:217`. |
| Dashboard refund without a local row applied once by the provider sweep (J1) | FIXED AND VERIFIED | `RazorpayFixRoundDTest.php:64`; REAL test-mode sweep run (Round D, `razorpay-test-mode-verification.md`). |
| Empty Razorpay collection without `items` is an empty list, not an error (J5) | FIXED AND VERIFIED | `RazorpayFixRoundDTest.php:389`; REAL `GET /disputes` answer. Non-empty dispute shape NOT TESTED against real API (C3). |
| Refund policy (eligibility, amounts) | OPEN (owner decision) | Owner decision. No automatic refund rules. |

## Section 12: recovery and reconciliation

| Requirement | Status | Evidence |
|---|---|---|
| Stuck webhook events re-queued after 10 idle min (and at least 5 min old), below 12 attempts | PASS | `RazorpayReconciliationTest`; operator guide 6.3. |
| Orphaned job lock (idle over 2 h) released; no repeat dispatch while the worker is down (J3, C1) | FIXED AND VERIFIED | `RazorpayFixRoundDTest.php:304`; operator guide 6.3. |
| Pending orders settled from Razorpay (`GET /orders/{id}/payments`) | PASS | `RazorpayReconciliationTest`; real Test Mode. |
| Late capture still credits after expiry | FIXED AND VERIFIED | SEC-01, R-M1: `RazorpayFixRoundBTest` (round B). |
| Reconcile is idempotent | PASS | Real Test Mode rerun; `RazorpayReconciliationTest`. |
| Scheduled every 5 min with overlap lock | PASS | `routes/console.php` (`everyFiveMinutes`, `withoutOverlapping(15)`, `onOneServer`). |
| Failed events replayable from admin, no double effect | PASS | Operator guide 7.2; `AdminRazorpayOpsTest`. |
| Deferred refund (before credit) retried | PASS | Operator guide 7.2; `RazorpayWebhookQueueTest`. |

## Section 13: fraud and anomaly monitoring

| Requirement | Status | Evidence |
|---|---|---|
| Anomaly rules (`failed_orders_24h`, `orders_1h`, `credited_amount_24h`, `signature_failures_1h`) | FIXED AND VERIFIED | G5: `RazorpayHardeningGapsTest`. |
| Monitoring only, nothing blocked | PASS | Design; operator guide 6.4. |
| Alerts after commit, with purchase id | FIXED AND VERIFIED | R-L1: `RazorpayFixRoundBTest` (round B). |
| Signature failures bounded | FIXED AND VERIFIED | N-03: `RazorpayFixRoundBTest` (round B). |
| Hourly schedule | PASS | `routes/console.php` (`hourly`, `withoutOverlapping`, `onOneServer`). |
| Alert review by admin | NOT TESTED | Needs a real alert in a staging run. |

## Section 14: real Test Mode

| Requirement | Status | Evidence |
|---|---|---|
| Checkout success credits once | PASS | Orders #10, #13, #27, #28. |
| Checkout failure records no credit | PASS | Order #11 (mock bank Failure). |
| Checkout cancelled, retryable, no credit | PASS | Order #26. |
| Admin partial refund settled by reconciliation, clawback once | PASS | Order #10, Rs10 refund; 840 to 790; rerun idempotent; audit 0 discrepancies. |
| Real Razorpay webhook delivery | BLOCKED | Needs zrok tunnel and Dashboard webhook entry (owner). |
| Physical Android device | BLOCKED | Owner phone unavailable. Android Razorpay disabled by design. |

## Section 15: web and Flutter

| Requirement | Status | Evidence |
|---|---|---|
| Website checkout shows success only after server says `paid` | PASS | `tests/wallet.test.tsx`; G8. |
| Website resume of processing order after refresh | FIXED AND VERIFIED | G8: `tests/wallet.test.tsx` (22 tests). |
| Website Vitest full suite | PASS | 464/464. |
| Website lint and build | PASS | 0 lint errors; build ok. |
| Website payment history and layouts at 360, 768, 1280 px | PASS | UI verification (no horizontal overflow). |
| Flutter Razorpay off by default (`LUVZY_RAZORPAY_CHECKOUT`) | PASS | Checkpoint step 5; operator guide 10.1. |
| Flutter `X-Client-Platform` sent | PASS | Checkpoint step 5. |
| Flutter analyze | PASS | Only the pre-existing `assets/video` warning (ENV-1). |
| Flutter tests | PASS | 277 passed; one `chat_test` polling flake passes alone. |
| Flutter Play token kept out of the credit transaction and hidden from serialization | FIXED AND VERIFIED | RZP-S3 (decrypt moved out of credit transaction, `$hidden`): `RazorpayReviewFixesTest`. |
