# Razorpay verification matrix (owner audit sections 3 to 15)

Companion to [razorpay-security-audit.md](razorpay-security-audit.md) and [razorpay-security-issues.md](razorpay-security-issues.md).

Status: `PASS`, `FIXED AND VERIFIED`, `FAIL`, `BLOCKED`, `NOT TESTED`, `OUT OF SCOPE`, `OPEN (owner decision)`, `OPEN (deployment)`.
Evidence names are test classes that exist under `luvzy-backend/tests/Feature`, or command results from the registry.
Citations verified by grep on 2026-12-01.

Section 16 (final hardening round) supersedes the SEC-02, SEC-03, SEC-04 and real-webhook rows in sections 5, 8, 9 and 14.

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
| Real Razorpay delivery reaches the server | PASS (REAL) | Supersedes the pre-tunnel status: `razorpay-test-mode-verification.md` section 7 records signed Test Mode deliveries, queue processing and provider redelivery. |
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
| Real Razorpay webhook delivery | PASS (REAL) | Supersedes the pre-tunnel status: `razorpay-test-mode-verification.md` section 7. Live Mode remains NOT READY. |
| Physical Android device | BLOCKED | Owner phone unavailable. Android Razorpay disabled by design. |

### 16.6 macOS Codex financial continuation (2026-12-01)

| Requirement | Status | Evidence |
|---|---|---|
| Refund/dispute protection commits atomically with settlement state | FIXED AND VERIFIED | CR-1; `RazorpayHostProtectionAtomicityTest`, former RED fault-injection cases now green. |
| Host attribution uses billed call minutes after recharge, including calls started earlier | FIXED AND VERIFIED | CR-2; two attribution cases in `RazorpayHostProtectionAtomicityTest`. |
| Concurrent dispute blocks newly chargeable call minutes | FIXED AND VERIFIED | CR-3; `FinancialMySqlDisputeCallPauseTest`, two independent-process commit orders. |
| Concurrent dispute blocks new chargeable chat and Spotlight spending, including old RR snapshots | FIXED AND VERIFIED | CR-4; `FinancialMySqlDisputeSpendingTest`, six independent-process cases; existing purchased chat allowance remains usable in `ChatPayPerUseTest`. |
| Duplicate noncrediting payment disputes cannot overwrite a credited payment's canonical dispute | FIXED AND VERIFIED | CR-5; `RazorpayDuplicatePaymentDisputeTest`, 24 direct settlement matrix cases. Real provider callback for this exact scenario NOT TESTED. |
| Complete isolated MySQL financial regression suite | PASS | 60 tests, 1,337 assertions; synthetic `luvzy_financial_test_3a5ce365084b`, two PHPUnit deprecations. No owner DB writes. |
| Independent diff security and correctness review | PASS (bounded) | No new confirmed high/critical finding; source review did not exercise provider delivery. The prior judge found no code defect and requested an independent MySQL run; the fresh independent judge returned PASS for scoped Test Mode financial hardening after verifying the remote CI run and separate-process harness. |
| Independent isolated MySQL financial runtime | PASS | GitHub Actions [run 46713432085](https://github.com/developeredison77-a11y/luvzy-backend/actions/runs/46713432085) on committed backend `8b01efa`: migrations through `2026_12_04_000001`, 60 tests/1,336 assertions, zero failures/errors/skips, two PHPUnit deprecations. Disposable loopback-only MySQL 8.0.33; no owner data or credentials. Does not include Claude's uncommitted API refactor. |
| macOS provider callback via temporary zrok gateway | BLOCKED | Gateway local allowlist and forwarding tests pass. This Mac's zrok account is not enabled, so no public URL or new provider delivery. Prior real provider Test Mode callbacks remain PASS in 16.5. |
| Combined tree after owner-confirmed concurrent API refactor | PASS (lead run) | Full SQLite backend 1,532/25,508; isolated MySQL financial 60/1,336. The changed MySQL assertion count reflects one of two valid race-outcome branches. Tester independently passed focused SQLite 56/373 with eight MySQL-only skips. The local tester's MySQL attempt was blocked by credential-file access and agent-local exec sessions; the separate CI run above completed the independent committed-code gate. |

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

## Section 16: final hardening round (2026-12-01)

Test classes are under `luvzy-backend/tests/Feature` (`Admin/` for the admin ones). Checked by grep on 2026-12-01.
Status values as in the register. `PASS` rows cite a real run or a code check; see the evidence column.

### 16.1 Admin MFA and step-up (SEC-02)

| Requirement | Status | Evidence |
|---|---|---|
| Every administrator needs TOTP after the password; no password-only panel access | FIXED AND VERIFIED | `Admin/AdminMfaTest` (`test_unenrolled_admin_is_forced_to_setup_and_blocked_everywhere_else`, `test_challenge_is_required_after_login_and_success_regenerates_the_session`, `test_remember_me_does_not_bypass_mfa`) |
| Enrolment secret bound to the browser session; first confirmed enrolment wins | FIXED AND VERIFIED | `Admin/AdminMfaTest` (`test_every_session_enrolling_gets_its_own_secret_and_every_setup_view_is_audited`, `test_the_enrolment_that_confirms_first_wins_and_the_other_session_cannot_overwrite_it`; review fix N1) |
| Recovery codes hashed, single use, shown once | FIXED AND VERIFIED | `Admin/AdminMfaTest` (`test_setup_confirmation_enables_mfa_and_shows_recovery_codes_once`, `test_recovery_code_works_exactly_once`, `test_step_up_accepts_a_recovery_code_once_and_audits_it`) |
| TOTP replay prevented | FIXED AND VERIFIED | `Admin/AdminMfaTest` (`test_replay_of_the_same_or_an_older_time_step_is_rejected`) |
| Attempt limits per administrator and IP, and IP-independent, with escalating lockout (24 h cap) | FIXED AND VERIFIED | `Admin/AdminMfaTest` (`test_failures_spread_over_many_ips_still_lock_the_account_and_raise_an_alert`, `test_lockouts_escalate_and_a_success_resets_them`, `test_slow_guessing_over_a_day_raises_an_alert_and_then_locks_the_account`; review fix M1) |
| Step-up `admin.mfa.recent` (10 min) on money, config, export, role, MFA-reset and payout-details routes | FIXED AND VERIFIED | `Admin/AdminStepUpCompletenessTest`, `Admin/AdminMfaTest` (`test_sensitive_actions_need_recent_mfa_and_the_window_expires`, `test_payout_details_need_a_recent_check`; review fix M2) |
| A new `admin.*` route without the MFA check, or a sensitive route without step-up, fails the build | FIXED AND VERIFIED | `Admin/AdminStepUpCompletenessTest`, `Admin/AdminMfaTest` (`test_every_admin_route_is_behind_mfa_and_the_sensitive_ones_need_step_up`) |
| Permission check runs before the step-up (403, not a code prompt) | FIXED AND VERIFIED | `Admin/AdminMfaTest` (`test_admins_without_the_permission_get_403_before_any_code_prompt`) |
| Enforcement switch ignored outside `local` and `testing` | FIXED AND VERIFIED | `Admin/AdminMfaTest` (`test_only_local_and_testing_can_switch_mfa_off`, `test_production_enforces_mfa_even_when_the_flag_is_off`); `DeploymentSecurityCheckTest` (`test_the_mfa_flag_is_ignored_with_a_warning_outside_local_and_testing`) |
| Deployment check fails when MFA would not be enforced | FIXED AND VERIFIED | `DeploymentSecurityCheckTest` (`test_a_deployment_where_admin_mfa_would_not_be_enforced_fails`) |
| Lost MFA: reset hierarchy (no self reset; only a super admin resets a super admin); CLI reset and unlock | FIXED AND VERIFIED | `Admin/AdminMfaTest` (`test_admin_cannot_reset_their_own_mfa`, `test_only_a_super_admin_can_reset_a_super_admins_mfa`, `test_super_admin_reset_needs_permission_step_up_reason_and_ends_target_sessions`, `test_cli_break_glass_reset`, `test_cli_unlock_lifts_the_attempt_lock_confirms_and_is_audited`) |
| Responses for MFA, recovery codes and bank details sent `no-store`; history encrypted and cleared | FIXED AND VERIFIED | `Admin/AdminMfaTest` (`test_pages_with_secrets_are_not_cacheable_and_history_is_encrypted_then_cleared`); `docs/admin-mfa.md` |
| Real browser: forced setup, recovery codes, second session to challenge | PASS | Browser run, `razorpay-test-mode-verification.md` section 7 |

### 16.2 Proxies, client IP and client platform (SEC-03, SEC-04)

| Requirement | Status | Evidence |
|---|---|---|
| `TRUSTED_PROXIES` accepts exact IPs or CIDRs; wildcard and `/0` refused | FIXED IN CODE | `PaymentProxyThrottleTest` (`test_allow_all_is_an_explicit_opt_in_and_a_wildcard_alone_is_never_trusted`) |
| Forwarded headers from an untrusted peer ignored (no limit dodge) | FIXED IN CODE | `PaymentProxyThrottleTest` (`test_forwarded_for_from_an_untrusted_peer_cannot_dodge_the_order_throttle`) |
| Payment limiters per member and per member plus resolved IP | FIXED IN CODE | `PaymentProxyThrottleTest` (`test_payment_limiters_have_a_per_member_limit_and_a_per_member_and_resolved_ip_limit`) |
| Webhook throttle IP-only, 600 a minute | FIXED IN CODE | `PaymentProxyThrottleTest` (`test_the_webhook_throttle_is_ip_only_and_600_a_minute`) |
| Production deployment settings checked, no secret printed | FIXED AND VERIFIED | `DeploymentSecurityCheckTest` (`test_good_production_settings_pass_and_no_secret_is_printed`) |
| Production verification through a real edge | BLOCKED (deployment) | Needs the production proxy or load balancer. Not done. |
| `X-Client-Platform` cannot widen access (every header variant) | FIXED | `RazorpayMatrixTest` (`test_app_tokens_cannot_pose_as_the_website_or_a_disabled_platform_through_the_header`, `test_no_header_variant_opens_the_app_channel_while_either_mobile_gate_is_closed`) |
| Mobile Razorpay stays disabled | PASS | `services.razorpay.android` and `ios` default `false`; `RazorpayClient::unavailableReason` |

### 16.3 Fraud controls and review workflow (FRAUD-1 to FRAUD-3)

| Requirement | Status | Evidence |
|---|---|---|
| Signature-failure pause at threshold, not below | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_signature_failures_pause_new_orders_at_the_threshold_and_not_below`) |
| `failed_payments` rule off by default | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_failed_payments_rule_is_off_by_default_and_pauses_at_its_threshold_when_enabled`) |
| Order burst pause, cooldown end, no recount of old orders | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_order_burst_pauses_at_the_threshold_ends_after_the_cooldown_and_does_not_recount_old_orders`) |
| A pause never blocks verify, webhook credit, spending or replays | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_a_restriction_never_blocks_verify_or_webhook_crediting_or_spending_and_replays_are_not_new_orders`) |
| Lifting a restriction needs the permission and recent MFA | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_an_admin_can_lift_a_restriction_only_with_the_permission_and_a_recent_mfa_check`) |
| Every review action route needs recent MFA | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_every_review_action_route_needs_a_recent_mfa_check`) |
| Recharge-frequency alert at threshold | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_abnormal_recharge_frequency_raises_an_alert_at_the_threshold_only`) |
| Spend right after a large credit alerts; one alert per credit | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_spending_right_after_a_large_credit_raises_an_alert_but_not_when_slow_or_small`, `test_one_large_credit_raises_at_most_one_spend_alert_across_hourly_runs_and_a_resolved_one_stays_resolved`) |
| Refunds and disputes in 90 days alert, including Dashboard refunds | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_repeated_refunds_or_disputes_in_ninety_days_raise_an_alert`, `test_refunds_made_in_the_razorpay_dashboard_without_a_local_refund_row_are_counted`) |
| Admin adjustment volume and single large adjustment alert, with the acting admin | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_unusual_admin_adjustments_alert_with_the_acting_admin_for_volume_and_for_a_single_large_one`) |
| Alerts acknowledged and resolved, audited; resolved alert does not return unless worse | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_acknowledging_and_resolving_an_alert_is_audited_and_a_resolved_alert_does_not_come_back_unless_it_gets_worse`) |
| Members see no alert detail | FIXED AND VERIFIED | `PaymentFraudControlsTest` (`test_the_monitor_page_lists_alerts_and_active_restrictions_for_admins_only_and_members_see_no_alert_detail`) |
| Monitoring only: nothing blocked except the order pause | PASS | Design; `PaymentRestrictionService` |

### 16.4 Discrepancies and controlled repair (DISC-1, DISC-2)

| Requirement | Status | Evidence |
|---|---|---|
| Audit upserts findings, marks gone ones `cleared_by_audit`, reopens without touching money | FIXED AND VERIFIED | `PaymentDiscrepancyWorkflowTest` (`test_the_audit_upserts_findings_marks_gone_ones_cleared_by_audit_and_reopens_them_without_touching_money`) |
| One finding per type and subject; two audits cannot overlap | FIXED AND VERIFIED | `PaymentDiscrepancyWorkflowTest` (`test_findings_are_unique_per_type_and_subject_and_two_audits_cannot_overlap`) |
| Wallet balance mismatch never auto-repaired; acknowledge and resolve with a note | FIXED AND VERIFIED | `PaymentDiscrepancyWorkflowTest` (`test_a_wallet_balance_mismatch_is_never_auto_repaired_and_can_be_acknowledged_and_resolved_with_a_note`) |
| Repair never credits a refunded or disputed purchase (`manual_review`) | FIXED AND VERIFIED | `PaymentDiscrepancyWorkflowTest` (`test_repair_never_credits_a_refunded_or_disputed_purchase_whose_ledger_credit_is_missing`) |
| Missing ledger credit restored exactly once, audited before and after | FIXED AND VERIFIED | `PaymentDiscrepancyWorkflowTest` (`test_repair_restores_a_missing_ledger_credit_exactly_once_and_audits_before_and_after`) |
| Captured-but-uncredited purchase credited once through normal settlement | FIXED AND VERIFIED | `PaymentDiscrepancyWorkflowTest` (`test_repair_credits_a_captured_but_uncredited_purchase_exactly_once_through_the_normal_settlement`) |
| Gateway outage during repair credits nothing | FIXED AND VERIFIED | `PaymentDiscrepancyWorkflowTest` (`test_a_gateway_outage_during_repair_credits_nothing_and_leaves_the_finding_open`) |
| Unexpected failure during repair audited, no partial state | FIXED AND VERIFIED | `PaymentDiscrepancyWorkflowTest` (`test_an_unexpected_failure_during_repair_is_audited_as_failed_and_leaves_no_partial_state`) |
| Resolving needs the permission | FIXED AND VERIFIED | `PaymentDiscrepancyWorkflowTest` (`test_resolving_needs_the_permission`) |

### 16.5 Real webhook delivery

| Requirement | Status | Evidence |
|---|---|---|
| Provider-originated webhook reaches the local stack and is processed | PASS (REAL) | `razorpay-test-mode-verification.md` section 7: orders #33, #34, #35, refund on #33, provider redelivery on #36, scheduler run |
| Unsigned provider delivery rejected | PASS (REAL) | Same section: first deliveries with no Dashboard secret, `400`, nothing stored |
| Provider redelivery of the same event id stored and credited once | PASS (REAL) | Same section: event id `U6fYJKjJ1DmKuj`, order #36 |
| Physical Android device | BLOCKED | Owner phone unavailable. Android Razorpay disabled by design. |
