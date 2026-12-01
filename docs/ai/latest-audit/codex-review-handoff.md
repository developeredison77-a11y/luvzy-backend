# Codex review handoff: Razorpay payments and admin MFA (2026-12-01)

Purpose: an independent review by a non-Anthropic model (Codex) of the final hardening round. This closes `SO-1`
(`razorpay-security-issues.md`, section 4), which is BLOCKED: no cross-model review has been obtained yet.

Please review the code and report findings. Do not change code, do not run migrations on any database, and do not commit.

## 1. Scope

Repository: `luvzy-backend` (Laravel). Website and app repos are out of scope for this review except where noted.

Baseline already pushed before this round: backend `d8df96d`, `e16e8dc`, `d1702c8`; website `9ee4c6b`; app `544fe07`.

This round is UNCOMMITTED. Commit range or hashes: `<COMMIT_PENDING>` (the lead fills these in). Until then, review the
working tree against the baseline. Use `git diff d1702c8 -- <paths>` for the backend, or the hashes once they exist.

In-scope paths (backend):

- `app/Services/Payments/` (CoinPurchaseService, RazorpayWebhookProcessor, RefundSettlementService, DisputeSettlementService,
  RazorpayReconciliationService, PaymentRestrictionService, PaymentRepairService, PaymentAnomalyService, PaymentDiscrepancyService,
  PaymentConsistencyAuditService, RazorpayClient, RazorpaySignature)
- `app/Services/Admin/AdminMfaService.php`
- `app/Http/Controllers/Api/RazorpayWebhookController.php`, `app/Http/Controllers/Api/WalletController.php`
- `app/Http/Controllers/Admin/AdminMfaController.php`, `app/Http/Controllers/Admin/PaymentReviewController.php`
- `app/Http/Middleware/EnsureAdminMfa.php`, `app/Http/Middleware/RequireRecentAdminMfa.php`, `app/Http/Middleware/TrustConfiguredProxies.php`
- `app/Support/ClientPlatform.php`
- `app/Console/Commands/` (CheckDeploymentSecurity, ResetAdminMfa, UnlockAdminMfa, ReconcileRazorpayPayments, SweepRazorpayRefundsAndDisputes, AuditPaymentConsistency, DetectPaymentAnomalies)
- `app/Jobs/ProcessRazorpayWebhookEvent.php`, `app/Providers/AppServiceProvider.php` (wallet rate limiters)
- `config/admin.php`, `config/services.php` (razorpay block), `config/app.php` (trusted proxies)
- `routes/web.php` (admin MFA and step-up middleware), `routes/api_wallet.php`, `routes/console.php`, `bootstrap/app.php`
- `database/migrations/2026_12_01_000001` to `2026_12_04_000001`

Out of scope: Agora and call media, Flutter UI, website UI, legal text, the physical device run, `ENV-1`, `ENV-2` (`AUD-023`).

## 2. Threat model

Assume each actor below may be hostile. Rank the attacks in each row by likelihood and impact.

| Actor | Capabilities | Goals to check |
|---|---|---|
| Unauthenticated internet | Reach the webhook URL. Send any body and headers. Rotate source IPs. | Forged or replayed webhook credits. Body floods. Signature bypass. Timing leaks. Forwarded-header spoofing against the webhook throttle. |
| Logged-in member (website or app token) | Create orders, verify, record failures, send any `X-Client-Platform` header, send any `X-Forwarded-For` header. | Price or coin tampering. Crediting an unpaid or other user's order. Double credit under concurrency. Dodging the order throttle. Using the app channel while a mobile gate is closed. |
| Person with an admin password | Sign in with the password only. | Get past MFA. Enrol their own device on someone else's account. Lock out other admins at scale (DoS). Use a remember-me cookie. Reach `no-store` pages from history. |
| Admin with a finance role but no step-up | Hold permissions such as `payments.refund`, `wallets.adjust`, `payments.reconcile`. | Act without a recent MFA check. Repair or credit a refunded purchase. Lift a restriction without audit. Alter discrepancies to hide a loss. |
| Misconfigured edge | Forward `X-Forwarded-For` from an untrusted peer, or leave the app reachable directly. | Limiter bypass. Wrong client IP in audit and alerts. |

## 3. The 10 highest-risk functions

Paths are relative to `luvzy-backend/`. Method names are as they appear in the code.

1. `app/Services/Payments/CoinPurchaseService.php`: `finalizePayment()` (public, line ~163) and the private `finalize()` (~194). The single credit path, with ledger key `coin-purchase:{id}`.
2. `app/Services/Payments/CoinPurchaseService.php`: private `captureWhileUncredited()` (~279). Capture and credit under one lock, plus the lost-capture re-fetch.
3. `app/Services/Payments/CoinPurchaseService.php`: `settleWithOutcome()` (~439). Idempotent settlement from a verified payment.
4. `app/Services/Payments/CoinPurchaseService.php`: `restoreMissingLedgerCredit()` (~531). Used by repair. Must credit at most once.
5. `app/Http/Controllers/Api/RazorpayWebhookController.php` (`__invoke`). Size cap, raw-body HMAC, shape check, dedupe, dispatch.
6. `app/Services/Payments/RazorpayWebhookProcessor.php`: `record()` (~62) and `apply()` (~167). Stored event, claim and apply under lock, status never regresses, replay cannot double-apply.
7. `app/Services/Payments/RefundSettlementService.php`: `applyProcessedRefund()` (~40) and `applyFailedRefund()` (~111). Clawback once, shared by webhook, reconcile and sweep.
8. `app/Services/Payments/DisputeSettlementService.php`: `apply()` (~46). Holds and spending pause. A decided dispute is never reopened by a late event.
9. `app/Services/Payments/RazorpayReconciliationService.php`: `sweepRefunds()` (~116) and `sweepDisputes()` (~192), plus `reconcilePurchase()` (~36). Remote reads, bounded budget, idempotent local writes.
10. `app/Services/Admin/AdminMfaService.php`: `verifyTotp()` (~165), `verifyEnrolmentCode()` (~142), `consumeRecoveryCode()` (~242), `beginAttempt()` (~331), `pendingSecret()` (~119), `confirmEnrolment()` (~201). Replay prevention, lockout counters, session-bound enrolment secret, single-use recovery codes.

Also review, with less depth: `app/Http/Middleware/EnsureAdminMfa.php`, `app/Http/Middleware/RequireRecentAdminMfa.php`,
`app/Services/Payments/PaymentRestrictionService.php` (`assertCanCreateOrder()`, `current()`, `lift()`),
`app/Services/Payments/PaymentRepairService.php` (`canRepair()`, `repairPurchase()`).

Note: there is no method called `verify` on `AdminMfaService`. The closest are `verifyTotp` and `verifyEnrolmentCode`.

## 4. Specific questions

1. Can a webhook body that fails HMAC, or exceeds `RAZORPAY_WEBHOOK_MAX_BYTES`, reach `record()` or any JSON decode that writes state?
2. Can the same provider event be applied twice when two workers claim it at once? Check `apply()` and the claim under `DB::transaction`.
3. Can `captureWhileUncredited()` capture a second authorized payment on an already-credited order, and is it then refunded rather than credited?
4. Can `restoreMissingLedgerCredit()` or `PaymentRepairService::repairPurchase()` credit a refunded or disputed purchase? The code says `manual_review`. Confirm that holds on every branch.
5. Does `RequireRecentAdminMfa` apply to every route that moves money or changes config, export or roles? Compare `routes/web.php` with `tests/Feature/Admin/AdminStepUpCompletenessTest.php`. Is anything missing?
6. Can the IP-independent lockout be bypassed by changing the admin account's identifier or the session? Check the cache keys in `beginAttempt()`.
7. Can an attacker who holds only the admin password obtain the TOTP secret, the enrolment secret or recovery codes? Check `pendingSecret()`, `peekPendingSecret()` and every response that renders the setup page.
8. Is the enrolment secret truly session-bound, so that a second session cannot confirm it? Check `confirmEnrolment()`.
9. Can `ClientPlatform::fromRequest()` or `RazorpayClient::unavailableReason()` be made to widen access with any header value? Check the no-widening rule for the app channel.
10. Can `TrustConfiguredProxies` be made to trust `X-Forwarded-For` from an untrusted peer, including via IPv6 forms, `REMOTE_ADDR` values or CIDR edge cases?
11. Does `PaymentRestrictionService` block only NEW orders? Confirm verify, webhook credit, spending and replays are not blocked.
12. Are the sweep and reconcile jobs idempotent if they run twice in parallel? Check the `withoutOverlapping` and `onOneServer` settings in `routes/console.php`, and whether the code also holds locks.

## 5. How to run the tests (no secrets)

Use the PHP binary directly. Do not use `php.bat`: it breaks on `|` inside `--filter`. Run from `luvzy-backend/`.

```
C:\Users\user\.config\herd\bin\php85\php.exe -d memory_limit=2G vendor/bin/phpunit --filter AdminMfaTest
C:\Users\user\.config\herd\bin\php85\php.exe -d memory_limit=2G vendor/bin/phpunit --filter AdminStepUpCompletenessTest
C:\Users\user\.config\herd\bin\php85\php.exe -d memory_limit=2G vendor/bin/phpunit --filter PaymentProxyThrottleTest
C:\Users\user\.config\herd\bin\php85\php.exe -d memory_limit=2G vendor/bin/phpunit --filter DeploymentSecurityCheckTest
C:\Users\user\.config\herd\bin\php85\php.exe -d memory_limit=2G vendor/bin/phpunit --filter PaymentFraudControlsTest
C:\Users\user\.config\herd\bin\php85\php.exe -d memory_limit=2G vendor/bin/phpunit --filter PaymentDiscrepancyWorkflowTest
C:\Users\user\.config\herd\bin\php85\php.exe -d memory_limit=2G vendor/bin/phpunit --filter RazorpayMatrixTest
```

Rules:

- Run one phpunit process per checkout at a time. `Storage::fake('local')` shares a folder, so parallel runs cause flakes.
- Check `phpunit.xml` before running. Do not point any test at `luvzy_db`, and do not load the owner's `.env`.
- MySQL concurrency tests (`FinancialMySql*`) need a synthetic database whose name starts with `luvzy_financial_test_`. Their
  credentials come from a local env file the owner keeps outside the repository. Do not open, print or copy that file. Load it
  only with the shell, and abort if the resolved database name does not start with `luvzy_financial_test_`.
- Known and unrelated: `QaStoriesVisibilityTest` "php as jpg" (`AUD-023`) fails on Windows Defender. Do not weaken or remove it.
  Known flake: `DemoMembersSeederTest` on Windows.
- Do not print any key, secret, webhook secret, token or recovery code in your output. Refer to them by name only.

## 6. What not to touch

- Do not edit any file. Report findings only, with `file:line`, severity (critical, high, medium, low), the problem and the suggested fix.
- Do not run `migrate`, `migrate:rollback`, `migrate:fresh` or any `db:` command. Do not run seeders.
- Do not open or print `.env` files, and do not read the owner's Razorpay keys.
- Do not commit, push, deploy or change the Razorpay Dashboard. Do not contact Razorpay or any external service.
- Do not call the live or test Razorpay API. The review is offline.
- Do not weaken, skip or delete tests to make them pass.

## 7. Output format

Return findings in this shape, one per item:

```
STATUS: PASS | FAIL | BLOCKED
MODEL: <the model name you report>
SUMMARY: <2-4 lines>
FINDINGS: <file:line — severity — problem — fix>  (or "none")
FILES: <files read>
EVIDENCE: <commands run and exact results>  (or "not run: <reason>")
RISKS: <what you could not verify>
RECOMMENDATION: <next step>
```

Name the model in `MODEL:`, since the lead reports which model reviewed the code.
