# Razorpay Test Mode verification (2026-11-30 and 2026-12-01)

Companion to [razorpay-security-audit.md](razorpay-security-audit.md). Isolated local stack, Razorpay **Test Mode**
keys (`rzp_test_`), mock bank, no real money. Keys and secrets are never written in this file.

The table separates three kinds of evidence:

- **REAL**: a call made to the Razorpay Test API, or a Razorpay-hosted Checkout page.
- **SIMULATED**: a webhook body with real Test Mode payment data, signed locally with the configured webhook secret, and
  posted to the local endpoint. Razorpay did not send it.
- **BLOCKED**: not done.

## 1. REAL: checkout, verify and capture

| Order | Result | Evidence | Notes |
|---|---|---|---|
| #10 | Success | Standard Checkout, mock bank Success, verify, server fetch and capture, +100 coins once. | Mode test, platform website. Ledger `coin-purchase:10`. Balance 640 to 740 (2026-11-30). |
| #11 | Failure | Mock bank Failure. `/failure` recorded. | No credit. |
| #13 | Success | Real test checkout after the R-series fixes. | +100 once. Balance 740 to 840. One ledger entry. |
| #26 | Cancelled | "Are you sure you want to exit?" then cancel. Failure recorded. | Retryable. No credit. |
| #27 | Success | Real test checkout (security round). | Credited once. |
| #28 | Success | Real test checkout (security round). | Credited once. |

## 2. REAL: admin refund settled without a webhook

- Admin partial refund of Rs 10 on order #10, through the admin UI. Razorpay Test API accepted the refund.
- No `refund.*` webhook was available (no tunnel), so the refund stayed `requested`.
- `payments:reconcile-razorpay` fetched the refund from Razorpay and marked it `processed`.
- 50 coins clawed back once: balance 840 to 790.
- Rerun of the reconcile command: no second clawback (idempotent).
- `payments:audit-consistency`: 0 discrepancies.

This is the G1 proof: a refund is settled by reconciliation when the webhook never arrives.

## 3. SIMULATED: webhook deliveries (local, signed, real Test payment data)

| Case | Result |
|---|---|
| `payment.captured` + `order.paid` + duplicate delivery | One credit. |
| Same body with a new event id | Treated as duplicate. One ledger entry. |
| Tampered body or bad signature | 400. Not stored. |
| Body over `RAZORPAY_WEBHOOK_MAX_BYTES` | 413, before signature work. |
| Bad payload shape (no `event` or `payload`) | 400. |

These prove the code path with the configured secret. They do not prove that Razorpay can reach the host, or that
the Dashboard is configured correctly.

Queue used: `QUEUE_CONNECTION=database`, `php artisan queue:work`.

One note: a `MemberPageUpdated` broadcast job failed once with SQLite `database is locked` on the scratch database.
The credit was not affected. This is a scratch SQLite artifact, not a production finding.

## 4. BLOCKED: real Razorpay webhook delivery

Not done. Razorpay has not delivered any webhook to the local stack. Reason: no public HTTPS tunnel and no Dashboard
webhook entry. Owner action required.

Steps for the owner (run on the developer machine, with placeholders replaced):

1. Install zrok from its official site and create an account.
2. Enable the machine with its own token (never paste it into docs or chat):

   ```bash
   zrok enable <ZROK_ACCOUNT_TOKEN>
   ```

3. Start the local backend: `php artisan serve --port=8010`.
4. Share it: `zrok share public http://127.0.0.1:8010`. Keep it running. Note the printed `https://` host.
5. In Razorpay Dashboard, Test Mode only: **Account & Settings → Webhooks → Add New Webhook**.
   - URL: `https://<ZROK_SHARE_HOST>/api/v1/payments/razorpay/webhook`
   - Secret: the value in `RAZORPAY_WEBHOOK_SECRET` (must differ from the key secret).
   - Events: `payment.authorized`, `payment.captured`, `payment.failed`, `order.paid`, `refund.created`,
     `refund.processed`, `refund.failed`, and the `payment.dispute.*` events listed in the operator guide 4.1.
6. Start the queue worker: `php artisan queue:work --tries=12`.
7. Buy a pack on `/wallet` with a Razorpay test card (Test Mode only).
8. Open `/admin/payments/webhooks`. Expect `payment.captured` and `order.paid` as `processed`, and the purchase as `paid`.
9. Issue a test refund from the admin page. Expect `refund.created`, then `refund.processed`, with one clawback.
10. Remove the Test Mode webhook entry and stop the tunnel when finished.

Pass criteria: the Razorpay Dashboard delivery log shows 2xx responses, and the admin monitor shows `processed` for the
real deliveries. Record the event ids and purchase id here, not the secret.

## 5. BLOCKED: physical Android device

Owner phone unavailable. Android Razorpay is off by design (server flag, Play enrolment flag and app compile-time
flag all required). Not tested on a device.

## Round D real sweep run (2026-12-01)

Command: `payments:sweep-razorpay-refunds-disputes` against the Razorpay **Test** API on the isolated stack (REAL).

- First run, before the fix: refunds of 6 purchases checked, nothing to apply. The refund on order #10 was not
  applied again. One clawback row already existed, and the balance stayed unchanged.
- First run, disputes: failed with `RazorpayGatewayException`. The real `GET /disputes` answered
  `{"entity":"collection","has_more":false}` without `items`. The client treated that as an error (finding J5).
  The command logs the exception class only and warns; it does not fail the run, so the exit code alone does not show
  a dispute failure.
- After the fix (empty collection without `items` is an empty list):
  - `Checked refunds of 6 purchases: nothing to apply`
  - `Swept disputes: none found`
  - exit 0

Not proven: a non-empty dispute list and `skip` paging against real Razorpay (finding C3). Every dispute read in this
run was empty.

## 6. Not claimed

- No real money moved.
- No Live Mode key was used.
- No production host was used.
