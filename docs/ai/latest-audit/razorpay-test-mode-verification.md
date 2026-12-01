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

## 4. SUPERSEDED on 2026-12-01: real Razorpay webhook delivery is PASS (see section 7)

The text below is the 2026-11-30 record, kept for history. The delivery itself was done on 2026-12-01 and is recorded in
section 7 (REAL).

Originally not done. Razorpay had not delivered any webhook to the local stack. Reason: no public HTTPS tunnel and no
Dashboard webhook entry.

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

## 7. REAL provider-originated webhook delivery (2026-12-01)

Result: **actual webhook delivery PASS (REAL).** Razorpay sent the webhooks itself (`Razorpay-Webhook/v1`, signed) to the
local stack through a public tunnel. Nothing in this section is simulated, except where a row says so.

Setup used (isolated, Test Mode only):

- Tunnel: zrok v2 (zrok2 2.0.11, checksum verified) to an isolated webhook-only gateway: `php -S 127.0.0.1:8020` with a
  router that allows only `POST /api/v1/payments/razorpay/webhook`. Every other path returns 404 publicly.
- Backend: isolated stack on scratch SQLite, `QUEUE_CONNECTION=database`, `php artisan queue:work`.
- Razorpay Dashboard: Test Mode webhook entry. The first entry was saved WITHOUT a secret (Dashboard showed "Secret: Not
  provided"). The owner then saved the secret, which must differ from the key secret.

Evidence (all REAL unless marked):

| Order | Event(s) from Razorpay | Result | Coins and ledger |
|---|---|---|---|
| (none) | First deliveries, unsigned | `400`, nothing stored. Correct: the secret was missing in the Dashboard. | None. |
| #33 | `payment.authorized`, `payment.captured`, `order.paid` (signed) | `200`. Processed by the queue (attempts = 1). The checkout callback also ran. | One credit, one ledger entry. |
| #34 | Real webhooks only (checkout callback BLOCKED on purpose, to simulate a lost callback) | Webhooks alone credited the order. | Credited once (+100). |
| #35 | `payment.failed` (signed) | `failure_recorded`. | No credit. |
| #33 refund | Admin refund Rs 10 through the admin UI. Razorpay sent `refund.created` (`refund_linked`) and `refund.processed` (`refunded`). | Settled once. | 50 coins clawed back once. Reconcile and `payments:audit-consistency` run afterwards: 0 changes, 0 discrepancies. |
| #36 | Gateway held one `payment.captured` response for 8 s (longer than Razorpay's 5 s timeout). Razorpay redelivered the SAME event id `U6fYJKjJ1DmKuj`. | Stored once, credited once. (Provider duplicate, REAL.) | One credit. |
| Scheduler | `php artisan schedule:run` | Ran `payments:reconcile-razorpay`. DONE. | No change. |

Browser MFA (REAL, not a webhook): forced admin setup (QR and manual key), recovery codes shown once, dashboard reached. A
second session with the password only was sent to `/admin/mfa/challenge`.

What this proves: Razorpay can reach the public endpoint, signed deliveries are accepted, unsigned or tampered deliveries are
rejected, the queue processes them, duplicates from the provider are stored and credited once, and the refund clawback runs
once.

Not proven or not recorded:

- Razorpay Dashboard delivery-log entries (the Dashboard's own 2xx records) are not copied here. The gateway access-log event
  IDs for #33–#36 and the refund are recorded below; cross-check them against the Dashboard before release.
- No production host, no Live Mode key, no real money moved.
- The zrok test webhook entry must be deleted or disabled after testing (see the production checklist, section 20).

### 7.x Razorpay event ids observed (gateway access log, provider-originated, UA `Razorpay-Webhook/v1`, signed, HTTP 200)

| Order | Event | Razorpay event id | Result |
|---|---|---|---|
| #33 | payment.authorized | U6fPRlTzkiFH3T | credited (no second credit) |
| #33 | payment.captured | U6fPSYYCB6Lk9E | credited (no second credit) |
| #33 | order.paid | U6fPSvdjGLBmMO | credited (no second credit) |
| #34 (callback blocked) | payment.authorized | U6fRi6nArx0xZx | credited once by webhook |
| #34 | payment.captured | U6fRiouSlMRVdB | credited |
| #34 | order.paid | U6fRjDUWZbKGU5 | credited |
| #35 | payment.failed | U6fTJq70JuXY7o | failure_recorded, no credit |
| #33 refund | refund.created | U6fVpZj18jEhlo | refund_linked |
| #33 refund | refund.processed | U6fVvZrvyyJW7R | refunded (50 coins clawed back once) |
| #36 | payment.captured (delivered twice by Razorpay after a forced 8 s response) | U6fYJKjJ1DmKuj | stored once, credited once |

Unsigned deliveries before the Dashboard secret was saved (e.g. U6f64beLUEibFT, U6f65Q5UYKZMUI, U6f65mT1DUP275 for order_U6f5ahu8NB8kQZ) were rejected with 400 and not stored, as designed. Razorpay kept retrying them; they remain rejected.
