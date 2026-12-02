# Razorpay financial concurrency suite (MySQL)

**macOS continuation, 2026-12-01:** The older 51-test count below is historical. The complete isolated synthetic MySQL suite passes **60 tests / 1,336 assertions on the combined backend tree** (an earlier race outcome yielded 1,337 assertions) on MySQL 8.0.33, with two PHPUnit deprecations. Added two independent-process call/dispute commit-order cases and six independent-process chat/Spotlight dispute cases (three after establishing a `REPEATABLE READ` snapshot). `FinancialMySqlContention` now checks a continuously observed blocked SQL statement through MySQL `PROCESSLIST`, including a deadlock-aborted query that a success-only query listener missed. The first macOS run's timing-assertion failure was harness-only; the corrected 18-case contention class passed 719 assertions, followed by the final 60-case suite. The synthetic database `luvzy_financial_test_3a5ce365084b` was migrated through `2026_12_04_000001`; no owner database was touched. These local runs were executed by the lead using independent database connections. An independent GitHub Actions [run 46713432085](https://github.com/developeredison77-a11y/luvzy-backend/actions/runs/46713432085) at committed `8b01efa` then migrated a fresh disposable MySQL 8.0.33 database and passed **60 tests / 1,336 assertions with zero skips, failures or errors**. That CI run verifies committed Codex changes, while the local run covers the separate uncommitted Claude API refactor. Neither is production MySQL deployment verification.

Companion to [razorpay-security-audit.md](razorpay-security-audit.md). Tests run on a **synthetic MySQL test database**,
never on a real environment.

## 1. Harness

- Each worker is a separate PHP process (`tests/Support/FinancialMySqlWorker.php`) with its own independent
  connection. No worker shares a connection or transaction with another.
- Shared helpers live in `tests/Feature/Concerns/FinancialMySqlHarness.php`.
- **GET_LOCK barriers** force a chosen interleaving. A worker waits on a named lock until the other worker has
  reached its stage. The stage map (`$stageOf`) decides which worker reaches the wallet lock queue first.
- **Held `FOR UPDATE`.** A test can hold a row lock in one transaction, then start the racing worker. A NOWAIT
  probe fails at once with MySQL error 3572, which proves the lock is held.
- **Processlist lock-wait proof.** The harness reads `information_schema` / `performance_schema` to confirm that one
  worker is actually waiting on a lock held by the other. This is an indirect proof (see limitations).
- **Fault injection mid-transaction.** A test raises an error after the wallet update and before commit, to check
  that nothing partial persists.
- **Deadlock retry** is exercised by `RazorpayDeadlockRetryTest` (G7, `attempts: 3`).

## 2. Scenarios

The table below lists the test methods in `tests/Feature/FinancialMySqlRazorpayContentionTest.php` and
`FinancialMySqlRazorpayConcurrencyTest.php` (scenarios a to f of the tester brief map to these methods).

| Scenario | Test method | What it proves |
|---|---|---|
| Credit vs chat package debit | `test_razorpay_credit_and_chat_package_debit_both_apply_exactly_once` | Both apply once under either order. |
| Credit races a chat send that needs the credit | `test_razorpay_credit_races_a_chat_send_that_needs_that_credit` | Send waits for credit; no false insufficient balance. |
| Credit vs call minute billing | `test_razorpay_credit_and_call_minute_billing_both_apply_exactly_once` | Both apply once. |
| Credit races a call minute that needs the credit | `test_razorpay_credit_races_a_call_minute_that_needs_that_credit` | Call minute sees credit; no double debit. |
| Refund clawback vs chat spend (balance for one) | `test_refund_clawback_and_chat_spend_with_balance_for_one_never_go_negative` | Wallet never negative. |
| Refund clawback vs call minute (balance for one) | `test_refund_clawback_and_call_minute_with_balance_for_one_never_go_negative` | Wallet never negative. |
| Two users, independent wallet locks | `test_two_users_payments_credit_independently_and_one_users_wallet_lock_never_blocks_the_other` | No cross-user blocking. |
| HTTP verify, webhook and reconcile on one purchase | `test_http_verify_webhook_and_reconciliation_queue_on_one_purchase_and_credit_once` | Credit once. |
| Service verify, webhook and reconcile released together | `test_service_verify_webhook_and_reconciliation_released_together_credit_once` | Credit once. |
| Failure after wallet update | `test_failure_after_the_wallet_update_leaves_no_partial_credit_and_reconciliation_credits_once` | No partial credit; reconcile then credits once. |
| Crash after wallet update, webhook queued behind | `test_a_crash_after_the_wallet_update_while_the_webhook_is_queued_behind_it_credits_once` | Credit once after crash. |

Earlier races (before the harness fix): two authorized payments with one capture (R2, 11 of 11 runs);
verify against webhook; reconcile against verify. These are in `FinancialMySqlRazorpayConcurrencyTest`.

## 3. Results

- `FinancialMySql` suite (the whole suite: call, chat, withdrawal and Razorpay): **51 passed**, on **3 of 3 runs**.
  Razorpay-specific tests within it: **26** (`FinancialMySqlRazorpayConcurrencyTest` 8 methods, and
  `FinancialMySqlRazorpayContentionTest` 11 methods expanding to 18 cases through its data providers). The first run
  after the harness fix is not counted, because the fix changed the harness.
- Deterministic contention set: 18 tests with GET_LOCK barriers and processlist lock-wait proof.
- Both race orders were reached for the chat, call and refund branches.
- Earlier in the integration review the suite passed 33 (including the two-authorized race, run 11 times), before the
  L-series fixes. The 51-test count is the current result.

## 4. Branches reached

- Credit first, then debit (chat and call).
- Debit first, then credit (chat and call wait for credit).
- Refund clawback first and after spend (balance for one): the clawback never drives the wallet below zero.
- Verify first, webhook first, reconcile first.
- Failure injected after wallet update, before commit: rolled back, no partial state.
- Lost capture re-fetch under lock (L1).

## 5. Limitations

- **Lock-wait proof is indirect.** The processlist shows a blocked session, but it does not prove the exact
  lock holder for each step. The NOWAIT probe and barriers make the intended order likely, not certain.
- **Timing residual.** Barriers reduce timing risk, but a rare OS scheduling pattern could still differ from the
  tested order. Repeated runs (3 of 3) reduce this risk. They do not remove it.
- **Synthetic database.** The test database is not production MySQL. Isolation level, versions and configuration
  may differ in production. Check the production MySQL version and isolation setting (see checklist).
- **Not covered:** Razorpay HTTP latency under load, multiple app servers on real network, queue driver other than
  database.
- **Windows fixture flake.** `DemoMembersSeederTest` fails on Windows in some runs because the fake-disk path
  changes per run. Unrelated, and the seeder and test were not changed.
