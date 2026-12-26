# Razorpay integration — operator guide

Status: operator guide for the coin-purchase integration (Razorpay Checkout on the website, server-side
verification, webhooks, reconciliation, admin tools). The API contract is in
[payments-and-calls-api.md](payments-and-calls-api.md). Live Mode is **not ready** until the checklist in
section 11 is complete and the owner has approved it.

Nothing in this guide is a secret. Replace every `<PLACEHOLDER>` and every `rzp_test_XXXXXXXX`-style value with
your own value, and keep real keys only in the server `.env` (or the host's secret store), never in git, tickets,
chat or logs.

## 1. Overview and money flow

1. The member picks a package. `POST /api/v1/wallet/orders` creates a coin purchase on the server. The server
   decides the user, package, price (integer paise), coins and currency, and stores an immutable package snapshot.
   It then creates a Razorpay order. The client never sends a price, coin count or user id that the server trusts.
2. The website opens Razorpay Checkout with the returned `order_id` and public key id.
3. On success, Checkout gives the client `razorpay_order_id`, `razorpay_payment_id` and `razorpay_signature`.
   The client sends them to `POST /api/v1/wallet/orders/{id}/verify`.
4. The server checks the Checkout signature (HMAC-SHA256 of `order_id|payment_id` with the key secret, compared in
   constant time). It then fetches the payment from Razorpay and requires the same order id, amount, currency and
   a `captured` status. If the payment is only `authorized`, the server captures it, but only while the order is
   still uncredited.
5. The credit step is `CoinPurchaseService::finalizePayment`. It is the single place that credits coins. Verify,
   the webhook (`payment.captured`, `order.paid`) and reconciliation all call it, so the order is credited once no
   matter which path gets there first. The ledger key is `coin-purchase:{purchase_id}`, and the database locks and
   unique keys stop a second credit.
6. Coins are credited only for captured payments. A failed, cancelled or merely authorized payment never adds coins.
7. If the order was already credited by a different payment id (a second attempt that also succeeded), nothing is
   credited or captured again. The extra payment id is recorded for a manual refund.

Webhook events and reconciliation do not trust the webhook body for money decisions beyond identifiers and
amounts. Reconciliation asks Razorpay directly.

## 2. Environment variables

Set these in the server `.env`. The defaults come from `config/services.php` and `.env.example`.

| Variable | Purpose | Default | Safe value |
|---|---|---|---|
| `RAZORPAY_ENABLED` | Master switch for **new** orders only. Verify, webhooks, refunds and reconciliation keep working when it is off. | `false` | `false` until keys, webhook and a test payment are verified; then `true` |
| `RAZORPAY_MODE` | `test` or `live`. Anything else is a configuration error. | `test` | `test` |
| `RAZORPAY_KEY_ID` | Public key id sent to Checkout. Must start with `rzp_test_` in test mode and `rzp_live_` in live mode. | empty | `rzp_test_XXXXXXXX` |
| `RAZORPAY_KEY_SECRET` | Server-only. Order API auth and checkout signature check. | empty | `<YOUR_KEY_SECRET>` (never commit) |
| `RAZORPAY_WEBHOOK_SECRET` | Server-only. Verifies `X-Razorpay-Signature`. Must differ from the key secret. | empty | `<YOUR_WEBHOOK_SECRET>` (strong random value) |
| `RAZORPAY_BUSINESS_NAME` | Display name in Checkout. | `Luvzy` | `Luvzy` |
| `RAZORPAY_CURRENCY` | Currency for orders. Read by `services.razorpay.currency`. | `INR` | `INR` |
| `RAZORPAY_WEBSITE_ENABLED` | Allow new purchases from the website. | `true` | `true` |
| `RAZORPAY_ANDROID_ENABLED` | Allow new purchases from Android. Also needs `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED=true`. | `false` | `false` |
| `RAZORPAY_IOS_ENABLED` | Allow new purchases from iOS. Keep off (see section 10). | `false` | `false` |
| `RAZORPAY_ORDER_EXPIRY_MINUTES` | Minutes an unpaid order stays open. After that it can no longer be replayed or captured (see 6.3), and reconciliation may expire it. | `1440` | `1440` |
| `RAZORPAY_REFUND_SWEEP_DAYS` | How far back (by purchase `paid_at`, and by dispute creation time) the daily provider sweep looks for refunds and disputes whose webhook was lost. | `180` | `180` |
| `RAZORPAY_WEBHOOK_MAX_BYTES` | Webhook bodies larger than this are refused with 413 before any signature or JSON work. | `262144` | `262144` |
| `RAZORPAY_ALERT_FAILED_24H` | Alert when one member has this many failed or cancelled orders in 24 hours. | `5` | `5` |
| `RAZORPAY_ALERT_ORDERS_1H` | Alert when one member creates this many orders in 1 hour. | `10` | `10` |
| `RAZORPAY_ALERT_AMOUNT_24H_MINOR` | Alert when one member's credited purchases reach this many paise in 24 hours. | `1000000` (INR 10,000) | `1000000` |
| `RAZORPAY_ALERT_SIGNATURE_FAILURES_1H` | Alert when one member has this many failed checkout signature checks in 1 hour. | `3` | `3` |
| `RAZORPAY_ALLOW_TEST_IN_PRODUCTION` | Lets test keys run when `APP_ENV=production`. Only for a deliberate staging-like setup; leave unset in real production. | unset (`false`) | unset |
| `RAZORPAY_BASE_URL` | Razorpay API base URL. Not in `.env.example`; leave the default. Production refuses anything that is not `https://`. | `https://api.razorpay.com/v1` | default |
| `RAZORPAY_TIMEOUT` | Seconds to wait for a Razorpay API response. Not in `.env.example`; leave the default. | `15` | default |
| `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED` | Owner confirms Play User Choice Billing enrolment. Android purchases are refused without it. | `false` | `false` until enrolment is confirmed in Play Console |
| `GOOGLE_PLAY_PACKAGE_NAME` | Play package name used for external transaction reporting. | empty | `<YOUR_PLAY_PACKAGE_NAME>` |
| `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` | File path to the service account JSON for the Play Developer API (not the content). Keep it outside `public/`. | empty | `<PATH_TO_SERVICE_ACCOUNT_JSON>` |
| `COIN_PURCHASES_DUMMY_ENABLED` | Free demo checkout that bypasses Razorpay. Not a payment. | `true` only when `APP_ENV` is `local` or `testing` | `false` or unset in production |
| `TRUSTED_PROXIES` | Proxy IPs/CIDRs whose `X-Forwarded-*` headers are trusted. Matters for the webhook throttle (see section 7). | empty | `<LOAD_BALANCER_IP_OR_CIDR>` (never `*`) |
| `TRUSTED_PROXIES_ALLOW_ALL` | Explicit opt-in to trust `X-Forwarded-For` from whichever peer connects, for platforms with dynamic edge IPs. Unsafe if the app is reachable directly (section 12.1). | `false` | `false` |

Rules the code enforces:

- **Key prefix must match the mode.** `rzp_test_` keys need `RAZORPAY_MODE=test`; `rzp_live_` keys need `live`. A
  mismatch means the server does not talk to Razorpay (`RAZORPAY_KEY_ID does not match RAZORPAY_MODE`).
- **Live is refused outside production.** `RAZORPAY_MODE=live` is ignored unless `APP_ENV=production`.
- **Test is refused in production** unless `RAZORPAY_ALLOW_TEST_IN_PRODUCTION=true`. Set this only with the owner's
  agreement.
- **`RAZORPAY_ENABLED` gates new orders only.** Verify, webhooks, refunds and reconciliation still work with it off,
  so orders already paid can still be credited.
- **Platform flags** are checked on new orders. A disabled platform returns `403`.
- **Android also needs** `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED=true`. Without it the API returns `403`
  (`billing_not_enrolled`), even when `RAZORPAY_ANDROID_ENABLED=true`.
- **The mobile app needs its own switch.** The Flutter build only shows Razorpay when compiled with
  `--dart-define=LUVZY_RAZORPAY_CHECKOUT=true` (default off).

After editing `.env`, clear the config cache:

```bash
php artisan config:clear
```

In production, where the config is cached, run `php artisan config:cache` after the change. Without this step, the
application keeps the old values.

## 3. API endpoints

All member routes are under `/api/v1/wallet`, require `auth:sanctum`, the member active and verified middleware, and
`throttle:api`. Website requests use the session cookie with `X-XSRF-TOKEN`. The app uses `Authorization: Bearer` and
sends `X-Client-Platform` (`ios`, or `android` otherwise). The header is declared by the client: the server uses it to
choose platform rules, but it is not a security boundary (see section 12).

| Method and path | Purpose | Status codes |
|---|---|---|
| `GET /api/v1/wallet` | Balance plus a `payments` block: `enabled`, `provider`, `mode`, `platform`, `dummy_enabled`, `unavailable_reason`. `mode` is `null` when the server is not configured. | `200` |
| `GET /api/v1/wallet/packages` | Active packages in their availability window. | `200` |
| `POST /api/v1/wallet/orders` | Create an order. Body: `package_id`, `idempotency_key` (UUID). Same key returns the same order. Throttled 10/min. | `201`, `403` platform disabled or Android not enrolled, `422` invalid package, `429` coin purchases temporarily paused for this member (fraud control, section 6.5; `{message, reason: payments_paused, retry_after}` plus a `Retry-After` header), `502` Razorpay refused or unreachable (no order saved), `503` not configured or disabled |
| `POST /api/v1/wallet/orders/{id}/verify` | Verify and finalize after Checkout. Body: `razorpay_order_id`, `razorpay_payment_id`, `razorpay_signature`. Throttled 20/min. | `200` paid and credited, `202` not captured yet (keep polling), `422` signature mismatch, `404` order not owned by the caller, `503` not configured |
| `POST /api/v1/wallet/orders/{id}/failure` | Record a client-side failure or dismissal. Body: `reason` (`cancelled` or `failed`), optional `code`, `description`, `razorpay_payment_id`. Shown to admins as a member report, not a gateway failure. | `200`, `404` |
| `GET /api/v1/wallet/orders` | Purchase history (paginated). | `200` |
| `GET /api/v1/wallet/orders/{id}` | One order's status, for polling. | `200`, `404` |
| `GET /api/v1/wallet/transactions` | Ledger history (paginated) plus a `summary` of totals. | `200` |

Order `status` moves through `created`, `processing`, `paid` or `failed`, then `refunded` or
`partially_refunded`. The client shows success only when the server says `paid`.

Webhook (no session, no CSRF, signature-verified):

| Method and path | Purpose |
|---|---|
| `POST /api/v1/payments/razorpay/webhook` | Razorpay delivery target. Throttled 600/min. Returns `413` for a body over `RAZORPAY_WEBHOOK_MAX_BYTES`, `400` for an invalid signature, a body that is not JSON or one without an `event` name and `payload` object, and `200` with `accepted` or `duplicate` otherwise. |

Admin routes are under `/admin/payments` (session login, admin permissions):

| Method and path | Permission | Purpose |
|---|---|---|
| `GET /admin/payments` and detail pages | `payments.view` | Purchases, filters, timeline |
| `POST /admin/payments/export` | `exports.create` (throttled 10/min) | Export |
| `GET /admin/payments/webhooks` | `payments.view` | Webhook event monitor |
| `POST /admin/payments/webhooks/{event}/replay` | `payments.reconcile` (30/min) | Replay one event |
| `POST /admin/payments/{purchase}/reconcile` | `payments.reconcile` (20/min) | Reconcile one purchase now |
| `POST /admin/payments/{purchase}/refunds` | `payments.refund` (20/min) | Start a refund (section 9) |

The admin pages never show secret values.

## 4. Razorpay Dashboard setup

### 4.1 Test Mode (do this first)

1. Log in to the Razorpay Dashboard and switch to **Test Mode**.
2. Go to **Account & Settings → API Keys** and generate a test key. Copy the key id into `RAZORPAY_KEY_ID`
   (`rzp_test_...`) and the secret into `RAZORPAY_KEY_SECRET`.
3. Go to **Account & Settings → Webhooks → Add New Webhook** (in Test Mode):
   - **Webhook URL:** `https://<public-host>/api/v1/payments/razorpay/webhook`. For local testing see section 5.
   - **Secret:** a strong random value you generate, for example with `openssl rand -hex 32`. Put the same value in
     `RAZORPAY_WEBHOOK_SECRET`. It must not equal the API key secret.
   - **Alert email:** a monitored mailbox.
   - **Active events:** `payment.authorized`, `payment.captured`, `payment.failed`, `order.paid`,
     `refund.created`, `refund.processed`, `refund.failed`, `payment.dispute.created`, `payment.dispute.won`,
     `payment.dispute.lost`, `payment.dispute.closed`, `payment.dispute.under_review`,
     `payment.dispute.action_required`.
4. Payment capture: the backend captures authorized payments itself. Enabling automatic capture in the Dashboard is
   also fine, because capture is idempotent on the server.
5. Set `RAZORPAY_MODE=test` and `RAZORPAY_ENABLED=true`. Keep `APP_ENV` out of `production` for this test.

### 4.1a Sideload Test Mode checkout (debug APK only)

Purpose: lets a sideloaded debug build of the mobile app buy coins through Razorpay **Test Mode** while Google Play
alternative billing is not enrolled. The Play Store build stays off. It is never available in production.

Env keys (server): `RAZORPAY_SIDELOAD_TEST_CHECKOUT=true` (strict literal `true`), plus `RAZORPAY_ENABLED=true`,
`RAZORPAY_MODE=test`, `RAZORPAY_KEY_ID=rzp_test_...`, `RAZORPAY_KEY_SECRET`, `APP_ENV=local`, and a development
`APP_URL`. The app build needs `LUVZY_RAZORPAY_CHECKOUT=true` and `LUVZY_SIDELOAD_TEST_BILLING=true`.

`RazorpayClient::sideloadTestCheckoutActive()` is true only when all five hold:

1. the flag is exactly boolean `true`;
2. `APP_ENV` is `local` or `testing` (staging and production never);
3. `APP_URL` host is `localhost`, `127.0.0.1`, `::1`, `*.test` or `*.localhost`;
4. the configuration is valid and `RAZORPAY_MODE=test`;
5. the key id starts with `rzp_test_`.

`RAZORPAY_ALLOW_TEST_IN_PRODUCTION` has no effect on it. When active, app (bearer-token) orders skip only the
`platform_disabled` and `billing_not_enrolled` gates; `disabled`, `not_configured`, fraud pauses, server-side pricing,
signature verification, locking and reconciliation are unchanged. A client-sent `external_transaction_token` is
discarded, and the order is stored with `play_report_status = sideload_test` and no token. The Google Play reporter
never reports such orders. The admin payments configuration shows `sideloadTestCheckoutActive`.

### 4.2 Live Mode (only after owner approval)

Do not start this section until the owner has approved live payments and Razorpay has approved the website domain
and KYC for the business.

1. Complete Razorpay activation (KYC) and website/domain approval in the Dashboard.
2. Switch to **Live Mode** and create **separate** live keys (`rzp_live_...`).
3. Create a **separate** webhook entry in Live Mode with its own secret. Use the production HTTPS URL from section 4.1.
   Use the same event list.
4. On the server: `APP_ENV=production`, `APP_DEBUG=false`, an `https` `APP_URL`, `RAZORPAY_MODE=live`, live keys, and
   the live webhook secret. Never reuse test keys or the test webhook secret.
5. Run `php artisan config:cache` and check the admin monitor (section 7) with one real small purchase that the
   owner approves.

## 5. Local webhook testing with a tunnel

Razorpay cannot call `localhost`. Use zrok2 for a temporary **Test Mode** webhook tunnel. The previous isolated Test Mode
run already proved provider-originated delivery; its event IDs and results are in
`docs/ai/latest-audit/razorpay-test-mode-verification.md` section 7. Repeat only when a changed gateway, webhook, queue or
environment needs a new end-to-end check.

1. Install [zrok2 for macOS](https://docs.zrok.io/docs/guides/install/macos/) and enable this machine with the existing
   account token through a private terminal. Do not put that token in this repository, shell history or a shared log.
2. Start the **isolated synthetic** Laravel Test Mode stack on `127.0.0.1:8010`, with a dedicated database and
   `QUEUE_CONNECTION=database`. Confirm `RAZORPAY_MODE=test`, the Test Mode key pair, and a distinct Test Mode webhook
   secret through private environment management. Never point this stack at the owner database.
3. Start the allowlisted gateway from the backend repository root:

   ```bash
   php -S 127.0.0.1:8020 tool/razorpay-webhook-gateway.php
   ```

   It accepts only `POST /api/v1/payments/razorpay/webhook` and forwards that request to the isolated backend. Every
   other path returns 404, including `/admin`, `/up` and source files. Check a forbidden path locally before opening a
   tunnel. Do not share port 8010 or expose the whole Laravel application.
4. In another terminal, share **only the gateway**:

   ```bash
   zrok2 share public http://127.0.0.1:8020
   ```

   zrok2 prints a temporary public `https://` URL. Keep it running only for the test.
5. In the **Test Mode** webhook entry, set the URL to the zrok2 URL plus the path:
   `https://<ZROK_SHARE_HOST>/api/v1/payments/razorpay/webhook`.
6. Start the queue worker (section 6). Without it, webhook events stay pending.
7. Make a test payment on the website with a Razorpay test card from Razorpay's test-card page. Use Test Mode only.
8. Open the admin **webhooks** monitor (`/admin/payments/webhooks`). The event should appear and move to `processed`.
   The purchase should move to `paid`.

Real delivery from Razorpay is different from the automated tests. The test suite posts bodies that it signs itself
with `hash_hmac` using the test webhook secret. That checks the code path but does not prove Razorpay can reach your
host. Only a real Test Mode delivery through the tunnel proves the Dashboard setup.

Remove the Test Mode webhook entry and stop the tunnel when you finish. Do not leave a public tunnel pointing at a
developer machine.

## 6. Queue and scheduler

### 6.1 Queue worker

Webhook events are stored first and then processed by the queued job `ProcessRazorpayWebhookEvent`. The job has up
to 12 attempts with backoff (1, 2, 5, 10, 30 and 60 minutes). A job that stays failed is marked with `failed_at`.

```bash
php artisan queue:work --tries=12
```

- `QUEUE_CONNECTION` is `database` in `.env.example`. `redis` also works.
- In production, run the worker under a supervisor (for example Supervisor or systemd) so it restarts on failure.
- `DB_QUEUE_RETRY_AFTER` must be longer than the longest job. The webhook job times out at 60 seconds, so the default
  of 90 is enough.

### 6.2 Scheduler

Add one cron entry for the Laravel scheduler:

```cron
* * * * * cd /path/to/luvzy-backend && php artisan schedule:run >> /dev/null 2>&1
```

The Razorpay job is `payments:reconcile-razorpay`, scheduled every five minutes with overlap protection and a cache
lock (so only one run works at a time). To run it by hand:

```bash
php artisan payments:reconcile-razorpay --limit=50
```

`--limit` sets how many purchases and stuck webhook events one run handles (default 50).

### 6.3 What reconciliation does

Each run:

1. **Settles pending orders.** It takes purchases in status `created`, `processing`, `failed` or `expired` that have a
   Razorpay order id, match the configured mode, are 2 minutes to 30 days old, and asks Razorpay for the order's
   payments (`GET /orders/{id}/payments`). On a `created`, `processing` or `failed` order an authorized payment is
   captured. On an `expired` order an authorized payment is never captured (outcome `expired_not_captured`). A captured
   payment is credited through the same finalization as verify and the webhook, including on an `expired` order, so a
   payment that succeeds after the order was marked stale still gets its coins once.
2. **Expires stale orders.** An unpaid order with no live payment (`created`, `authorized` or `captured`) and older
   than `RAZORPAY_ORDER_EXPIRY_MINUTES` is marked `expired`. Expiring never removes a payment that later arrives. The
   late payment still credits.
3. **Re-queues stuck webhook events.** Events that are unprocessed, not failed, at least 5 minutes old, below 12
   attempts, and not updated for the last 10 minutes are queued again. The idle check avoids queuing a job that is
   already retrying. An event idle for more than 2 hours is treated as orphaned: its unique job lock is released before
   it is queued again, so a lost job cannot block re-queues for the full 8 h lock. Each such re-queue also sets the
   event's `updated_at` to now, so while the worker is down an event is re-dispatched at most once every 2 hours, not on
   every run.

4. **Settles refund requests without a webhook.** Refund requests in `creating`, `unknown` or `requested` that no
   `refund.*` webhook settled within 5 minutes (current mode only, bounded by `--limit` and the time budget) are looked
   up at Razorpay: by refund id (`GET /payments/{id}/refunds/{refund_id}`), or for a row without a refund id by listing
   the payment's refunds and matching `notes.local_refund_id`. `processed` applies the same clawback as the
   `refund.processed` webhook (once; a late webhook is then a no-op), `failed` releases the reservation, `pending` only
   records Razorpay's status. A refund that cannot be found is left untouched. The admin "Reconcile now" action also
   settles the purchase's open refunds.

The command prints the counts per outcome (`credited`, `processing`, `expired`, `pending`, `error` and so on). Errors
are logged with the purchase id and exception class only.

**Order expiry.** Razorpay orders have no expiry of their own, so the server enforces one. A replayed order (same idempotency key) that is `expired`, older than `RAZORPAY_ORDER_EXPIRY_MINUTES` while uncredited, or whose package is no longer available is closed as `expired` and `POST /api/v1/wallet/orders` answers `409` with `{"reason": "order_expired"}`; the member starts a new purchase with a fresh key at the current price. An authorized payment on such an order is never captured (outcome `expired_not_captured`; Razorpay releases uncaptured payments automatically). A payment that was already captured (for example by account auto-capture) is still credited once, and a `captured_after_expiry` alert is raised for admin review. Nothing is refunded automatically.

### 6.3a Provider sweep for refunds and disputes

`payments:sweep-razorpay-refunds-disputes` runs daily at 03:10 (`withoutOverlapping`, `onOneServer`; options `--limit=100 --budget=240`; current mode only). It recovers money events whose webhook was lost, including refunds issued in the Razorpay Dashboard (no local refund row):

1. Refunds: for credited purchases (`paid`, `partially_refunded`) paid within `RAZORPAY_REFUND_SWEEP_DAYS`, it reads `GET /v1/payments/{id}/refunds?count=100` and applies every `processed` refund not yet applied through the same settlement code as the `refund.processed` webhook (one clawback per refund id). Failed or pending refunds never move coins.
2. Disputes: it pages `GET /v1/disputes?from&to&count=100&skip` (up to 2,000) and applies each dispute through the same code as the `payment.dispute.*` webhooks. The sweep only acts when the stored state changes, so it never re-pauses a buyer or re-holds a host after an admin lifted it. Final states (`won`, `lost`, `closed`) are never reopened.

Admin **Reconcile now** on a credited purchase also sweeps that purchase's refunds. Limits:

- A payment with more than 100 refunds is only partly read.
- Purchases older than the sweep window, and disputes created before it, rely on their webhook.
- Refund coverage (C2): the refund pass checks up to `--limit=100` purchases per run, rotating (least recently checked
  first). Each credited purchase is therefore rechecked about every N/100 days, where N is the number of credited
  purchases in the window. At scale, raise `--limit` or `--budget`, or run the sweep more often.
- Time budget (C2): the dispute pass shares the `--budget` (240 s) with the refund pass. When refunds use up the budget,
  the dispute pass is skipped and reports `budget_reached`.
- Dispute shape (C3): a non-empty dispute list (`items` with dispute objects, and `skip` paging) is not yet proven
  against the real Razorpay API. Test Mode runs so far returned only an empty collection.
- Razorpay returns an empty collection without `items` when there is nothing to list. The client treats that as an
  empty list.

### 6.4 Consistency audit and anomaly alerts

- `payments:audit-consistency` (daily 02:40, read-only) reports credited purchases without a matching ledger credit,
  coin purchase ledger entries without a matching credited purchase, clawback totals that differ from the purchase,
  wallets whose balance differs from the ledger, and purchases with duplicate payments (manual refund review). It prints
  counts and ids only, exits non-zero when a discrepancy is found and logs a warning to the `payments` log. Duplicate
  payments are listed separately as "needs manual refund review": informational, not part of the discrepancy total or
  the exit code. The webhook monitor shows the latest total as "Ledger discrepancies". It never changes data.
- `payments:detect-anomalies` (hourly) raises per-member alerts when the `RAZORPAY_ALERT_*` thresholds are reached
  (failed or cancelled orders, orders per hour, credited amount, checkout signature failures). Alerts are listed under
  "Payment alerts" on the webhook monitor (member id, rule, count, window, plus a count per rule). Every open or
  acknowledged alert is listed however old it is (only resolved alerts age out, after the 30-day prune), most recently seen
  first, up to 50 rows per list with an "and N more" note beyond that. Monitoring only:
  nothing is blocked by an alert itself (temporary order pauses are separate, section 6.5). Signature failures are bounded: after a member reaches the threshold within the hour, further
  failures write no rows and no log lines. `captured_after_expiry` alerts (written after the credit commits, with a
  link to the purchase; "after expiry" is judged from the Razorpay payment's own `created_at`) have their own pinned
  list, kept until resolved. Column added: `payment_alerts.coin_purchase_id`.
- The `refunds_disputes_90d` rule counts a purchase when it had a processed local refund row, a dispute, a refund
  clawback debit (`coin_purchase_refund` ledger entry) or a `last_refund_at` in the window. `coin_purchases.last_refund_at`
  is set when `RefundSettlementService` applies a processed refund, so a refund made in the Razorpay Dashboard (no local
  refund row, possibly no debit when the coins were already spent) is counted too.
- `payments:audit-consistency` also keeps what it finds as reviewable rows (`payment_discrepancies`, section 6.7). It still never
  changes money.
- The scheduled reconcile also looks at `expired` purchases created in the last 30 days: a payment captured on the
  gateway side after the order expired is credited once. An authorized payment is still never captured.
- Changing a package's price, coins, bonus coins or currency, or disabling it, closes that package's open uncredited
  orders (`created`, `processing`, `failed`) as `expired` under row locks and writes an audit entry
  `coin_packages.open_orders_expired` with the count. No money moves.
- Payment security warnings (signature failures, order or payment mismatches, anomalies, audit discrepancies) go to
  `storage/logs/payments-YYYY-MM-DD.log` (channel `payments`, 30 days). They contain ids, rule names and counts only,
  never payloads, contact details or secrets.
- Money-moving transactions without a gateway call (crediting, recording a failure, refund clawback) retry up to 3
  times on a MySQL deadlock.

### 6.5 Fraud controls: temporary order pauses

Three high-confidence rules can pause **new coin orders** for one member for a short cooldown. A pause is temporary,
configurable, reversible by an admin and enforced in one place only: `POST /api/v1/wallet/orders` (`CoinPurchaseService::createOrder`).
It answers `429` with `{"message": "Coin purchases are temporarily paused on your account. Please try again later.", "reason": "payments_paused", "retry_after": <seconds>}`
and a `Retry-After` header. The member never sees a rule, a threshold or an alert. A pause never blocks checkout verify, webhooks,
reconciliation or the crediting of an order that already exists, never touches a balance or spending, and an idempotent replay of
an order created earlier is not a new order, so it is not blocked. Nothing here confiscates coins, reverses a legitimate
transaction or suspends an account.

Rules are evaluated when the member tries to create an order. Once a pause ends or is lifted, only events after that moment count
**for every rule** (the baseline is the end or lift time of the member's latest pause under any rule), so the same history cannot
restrict the member again, neither under the same rule nor under another one. Every pause raises (or reuses) the matching monitoring alert and is stored in
`payment_restrictions` (`user_id`, `rule`, `reason`, `starts_at`, `ends_at`, `lifted_at`, `lifted_by_admin_id`, `lift_reason`,
`payment_alert_id`). An admin lifts it from the webhook monitor page (section 6.6).

| Rule | Trips when | Default | Cooldown default |
|---|---|---|---|
| `signature_failures` | at least `threshold` checkout signature failures in 1 hour | on, 5 | 60 min |
| `failed_payments` | at least `threshold` gateway-failed or member-cancelled orders in 24 hours | off, 8 (legitimate bank declines make it noisy; enable after reviewing alert volume) | 30 min |
| `order_burst` | at least `threshold` orders created in 1 hour | on, 15 | 30 min |

### 6.6 Review workflow on the webhook monitor page

`/admin/payments/webhooks` lists open and acknowledged alerts (resolved ones leave the list), the restrictions in force and the open
audit findings. Actions need the `payments.reconcile` permission and a recent MFA check (`admin.mfa.recent`), and each one is written to
the admin audit log (`admin_audit_logs`) with the acting admin, the reason or note and, where it changes something, before and after values:

| Action | Input | Audit action |
|---|---|---|
| Acknowledge alert | none | `payments.alert_acknowledge` |
| Resolve alert | note, 10 to 1000 characters | `payments.alert_resolve` |
| Lift restriction | reason, 10 to 1000 characters | `payments.restriction_lift` |
| Acknowledge finding | none | `payments.discrepancy_acknowledge` |
| Resolve finding | note, 10 to 1000 characters | `payments.discrepancy_resolve` |
| Repair finding | reason, 10 to 1000 characters | `payments.discrepancy_repair` |

A resolved alert stays resolved: the same situation does not raise a new alert, but a worse count (or the window passing) does.
`spend_after_large_credit` alerts are keyed to the purchase credit (`payment_alerts.coin_purchase_id`): one credit raises at most one
alert however many hourly scans see it, and a resolved one stays resolved for that credit. Housekeeping deletes only **resolved**
alerts older than the longer of 30 days and the alert's own window; open and acknowledged alerts (including the pinned
`captured_after_expiry` ones) are never pruned. The 500-row scans (spend after credit, large admin adjustments) read the newest rows first.

Further monitoring alerts (no restriction; alerts only; each rule has its own switch):

| Alert rule | Raised when |
|---|---|
| `recharge_frequency_24h` | at least `threshold` credited purchases in 24 hours |
| `spend_after_large_credit` | at least `spend_percent` of a purchase credit of `large_credit_coins` or more is spent within `window_minutes` of it (refund clawbacks and admin adjustments are not spending); one alert per credit |
| `refunds_disputes_90d` | at least `threshold` purchases with a processed refund (by the refund row's `coin_purchase_refunds.created_at`) or a dispute (by `disputed_at`) in 90 days; a later touch of the purchase row does not count |
| `admin_adjustment_volume` | one admin posted at least `threshold` wallet adjustments in 24 hours (records the admin id) |
| `admin_adjustment_large` | one wallet adjustment of at least `threshold_units` coins in 24 hours (records the admin id and the member) |

`payment_alerts` gained `status` (open, acknowledged, resolved), `acknowledged_by_admin_id`, `acknowledged_at`, `resolved_by_admin_id`,
`resolved_at`, `resolution_note` and `admin_user_id`; `user_id` is now optional (an admin-volume alert spans several members).

### 6.7 Recoverable discrepancies

`payments:audit-consistency` upserts each finding into `payment_discrepancies` (`type` = the check name, `coin_purchase_id` or
`wallet_account_id`, `details` json with ids and amounts only, `detected_at`, `last_seen_at`, `status` open, acknowledged or resolved,
`resolution`, `resolved_by_admin_id`, `resolved_at`). Each row has a non-null `subject_key` (`p:{purchase id}` or `w:{wallet id}`) with a
unique index on (`type`, `subject_key`), so a finding exists once even for wallet findings (NULLs are distinct in the older unique
index); the audit also tolerates losing an insert race. A finding the next run no longer sees is marked resolved with the resolution
`cleared_by_audit` (never deleted), and one that comes back after that reopens. A finding a **person** resolved (or repaired) stays
resolved while its facts are unchanged (`details_hash`; for a wallet it is the owner and the size of the gap between balance and
ledger, so ordinary activity on a still-mismatched wallet is not news). When the facts change it reopens (`reopened_at`) and what was
decided before is appended to `resolution_history` (json, never rewritten). Informational types (duplicate payments) are listed but
never counted in the exit code, and follow the same resolved-while-unchanged rule. `payments:audit-consistency` takes a cache lock
(`payments:audit-consistency`, 30 minutes), so a manual run and the scheduled run cannot overlap: the second is skipped with a message.

An admin can acknowledge a finding or resolve it with a note. There is exactly one controlled repair, for the two classes that can be fixed
through the existing idempotent paths:

1. A purchase marked credited that has **no ledger credit**: the credit is posted with the normal ledger key `coin-purchase:{id}`, so it can
   exist once only. It is refused (outcome `manual_review`) when a ledger entry with that key exists but differs, when the member's
   coin wallet balance already differs from its ledger sum (the coins may already be in the balance), or when the purchase has any
   refund or dispute history (status other than `paid`, `refunded_minor`, `coins_clawed_back` or `clawback_shortfall` above 0,
   applied refund ids, a dispute status or `disputed_at`): the true balance history is unknown and a person decides through the
   audited wallet adjustment.
2. A purchase that is **not credited** but Razorpay shows as captured: the normal gateway-verified reconcile and settle path runs, under the
   same purchase and wallet locks as a webhook, so a concurrent webhook and repair credit once (covered by a MySQL concurrency test).

The audit entry records the purchase status, the number of ledger credits and the wallet balance before and after, plus the outcome. A second
run of the repair is a no-op (`already_consistent`). A **wallet projection mismatch (balance differs from the ledger) is never
repaired in the app**: a wallet adjustment (`wallets.adjust`) moves the balance and the ledger together, so it cannot close the gap.
Acknowledge it, investigate outside the app, then resolve the finding with a note. A repair that cannot finish (Razorpay unreachable,
`manual_review`, mode mismatch) credits nothing and leaves the finding open; the failed attempt is audited. An unexpected exception
during a repair is reported, audited as `failed` (outcome `exception`, with the exception class only) and shown as an error message;
the repair runs in its own transactions, so nothing is left half done.

### 6.8 Fraud control configuration

Set in `config/services.php` under `services.razorpay.fraud.*` (environment defaults below; the code falls back to the same defaults when a key is missing).
Run `php artisan config:clear` (or `config:cache`) after a change.

| Setting | Env | Default |
|---|---|---|
| `signature_failures.enabled` / `.threshold` / `.cooldown_minutes` | `RAZORPAY_FRAUD_SIGNATURE_ENABLED` / `_THRESHOLD` / `_COOLDOWN_MINUTES` | `true` / `5` / `60` |
| `failed_payments.enabled` / `.threshold` / `.cooldown_minutes` | `RAZORPAY_FRAUD_FAILED_PAYMENTS_ENABLED` / `_THRESHOLD` / `_COOLDOWN_MINUTES` | `false` / `8` / `30` |
| `order_burst.enabled` / `.threshold` / `.cooldown_minutes` | `RAZORPAY_FRAUD_ORDER_BURST_ENABLED` / `_THRESHOLD` / `_COOLDOWN_MINUTES` | `true` / `15` / `30` |
| `recharge_frequency_24h.enabled` / `.threshold` | `RAZORPAY_FRAUD_RECHARGE_ENABLED` / `_THRESHOLD` | `true` / `6` |
| `spend_after_large_credit.enabled` / `.large_credit_coins` / `.window_minutes` / `.spend_percent` | `RAZORPAY_FRAUD_SPEND_ENABLED` / `_LARGE_CREDIT_COINS` / `_WINDOW_MINUTES` / `_PERCENT` | `true` / `5000` / `15` / `80` |
| `refunds_disputes_90d.enabled` / `.threshold` | `RAZORPAY_FRAUD_REFUNDS_ENABLED` / `_THRESHOLD` | `true` / `3` |
| `admin_adjustment_volume.enabled` / `.threshold` | `RAZORPAY_FRAUD_ADMIN_VOLUME_ENABLED` / `_THRESHOLD` | `true` / `10` |
| `admin_adjustment_large.enabled` / `.threshold_units` | `RAZORPAY_FRAUD_ADMIN_LARGE_ENABLED` / `_UNITS` | `true` / `10000` |

The first four alert rules (failed orders, orders per hour, credited amount, signature failures) keep their `RAZORPAY_ALERT_*` thresholds.
The signature rule keeps up to its threshold of failure rows per member per hour (the larger of the alert and the pause threshold).

## 7. Webhook behaviour and troubleshooting

### 7.1 How a delivery is handled

1. The raw request body is checked against `X-Razorpay-Signature` (HMAC-SHA256 with `RAZORPAY_WEBHOOK_SECRET`) before
   anything else. Invalid signatures get `400` and nothing is stored.
2. The event is stored with only the fields needed to apply it: ids, amounts, currency, statuses and error codes.
   Card, bank, contact, wallet and notes data are not stored. The local refund id is kept from `notes`.
3. The event is deduplicated by `X-Razorpay-Event-Id`. If the header is missing, the SHA-256 of the body is used.
   A repeat of an event that already applied returns `duplicate`.
4. The response is `200 accepted` (or `duplicate`). Razorpay needs a 2xx within 5 seconds, so work happens in the
   queued job.
5. The job applies the event once. Each credit and clawback also has its own ledger key, so a redelivery, a replay
   or a race with verify cannot credit twice.
6. Status never moves backwards: a late event cannot reopen a decided dispute, and a refund cannot mark a finished
   refund as pending again.

Events handled: `payment.authorized`, `payment.captured` and `order.paid` (credit), `payment.failed` (record),
`refund.created` (link), `refund.processed` (clawback), `refund.failed` (release), and the `payment.dispute.*` events.
Other events are stored and marked `ignored`.

### 7.2 Monitor states

The admin webhook page (`/admin/payments/webhooks`) shows each event and its state:

| State | Meaning | What to do |
|---|---|---|
| `processed` | Applied. The `result` column says what happened (for example `credited`, `duplicate_payment`, `refunded`). | Nothing. |
| `pending` | Stored, not applied yet. | Check the queue worker is running. Reconciliation re-queues after 10 idle minutes; after 2 idle hours the orphaned job lock is released first. |
| `deferred` (`deferred_not_credited`) | A refund arrived before its payment was credited. | Retried automatically with backoff. Act only if it stays for hours. |
| `failed` | The job failed all attempts. `last_error` has the exception class. | Fix the cause, then use **Replay**. |
| `mode_mismatch` | The event belongs to a different Razorpay mode than the server is set to. | Check `RAZORPAY_MODE` and keys. Fix the config, then replay. The event is not final. |

**Replay** re-queues an event. An event that already applied is not applied again, so a replay cannot credit or claw
back twice.

### 7.3 Common errors

| Symptom | Likely cause | Fix |
|---|---|---|
| Webhook returns `400 Invalid webhook signature.` | Webhook secret in `.env` differs from the Dashboard entry, or a proxy changed the body bytes (re-encoded JSON, changed whitespace). | Copy the secret again, run `php artisan config:clear`, and check the proxy does not rewrite request bodies. |
| Webhook returns `400 Invalid webhook payload.` | Body is not JSON. | Check the URL and proxy; it must reach the webhook route. |
| Events stay `pending` | Queue worker is down or not reading the same queue. | Start or restart the worker. Check `QUEUE_CONNECTION`. |
| Events `failed`, purchases not credited | Job exception (for example a Razorpay outage or a config error). | Read `last_error`, fix the cause, then replay. |
| `mode_mismatch` | Keys or `RAZORPAY_MODE` changed after orders were created in the other mode. | Restore the old mode for those orders, or handle them manually. Do not mix modes. |
| `429` with `reason: payments_paused` on `POST /wallet/orders` | A fraud rule paused new orders for this member (section 6.5). Existing orders still verify and credit. | Wait for `retry_after`, or lift the pause on the webhook monitor (needs `payments.reconcile` and a recent MFA check). |
| `429 Too Many Requests` on the webhook | More than 600 requests a minute from one IP. Behind a load balancer without `TRUSTED_PROXIES`, all traffic shares the proxy IP. | Set `TRUSTED_PROXIES` to the proxy's IP or CIDR. Never use `*`. |
| Webhook `404` | Wrong path or missing `/api/v1`. | Use `/api/v1/payments/razorpay/webhook`. |
| Razorpay shows the webhook as disabled | Razorpay retries non-2xx responses for 24 hours, then disables the webhook. | Fix the cause, then re-enable the webhook in the Dashboard. Reconciliation covers the gap. |

## 8. Secret rotation

### 8.1 Webhook secret

1. Pick a quiet window (low traffic).
2. Generate a new secret. Update it in the Dashboard webhook entry and in `RAZORPAY_WEBHOOK_SECRET` in the same
   change window.
3. Run `php artisan config:clear` (or `config:cache`).
4. Events Razorpay retries after the change still carry the old signature, so they are rejected with `400`. Check the
   Razorpay Dashboard delivery log for rejected deliveries. Run `php artisan payments:reconcile-razorpay`: for pending
   orders it asks Razorpay for the payment state, so it recovers credits whose webhook was rejected. Replay any stored
   event you still need from the monitor.

### 8.2 API keys

1. Create the new key in the Dashboard (test or live, matching `RAZORPAY_MODE`).
2. Update `RAZORPAY_KEY_ID` and `RAZORPAY_KEY_SECRET` together.
3. Run `php artisan config:clear` (or `config:cache`). Check a test order with `GET /api/v1/wallet` (`payments.enabled`).
4. Revoke the old key in the Dashboard after a successful check.

### 8.3 APP_KEY

Changing `APP_KEY` makes encrypted values unreadable unless the old key stays available. Add the previous key to
`APP_PREVIOUS_KEYS` (comma-separated) before or at the same time as the change, so old encrypted values still decrypt.
Remove the old key only after the data is re-encrypted. Never put key values in docs or tickets.

## 9. Refunds and disputes

### 9.1 Refunds (admin-initiated)

- An admin starts a refund from `/admin/payments/{purchase}/refunds` (permission `payments.refund`).
- The server first saves a local refund row with the amount reserved. Only then does it call Razorpay. This means a
  refund is not counted twice in the refundable amount.
- The request carries an `X-Refund-Idempotency` header and the local refund id in `notes`, so a retry returns the same
  Razorpay refund.
- If Razorpay's answer is lost, the row stays `creating`, `unknown` or `requested` until either a `refund.*` webhook
  or the reconciliation refund pass settles it. The pass picks up refunds not updated for 5 minutes (see 6.3).
- A `processed` refund is the only thing that claws back coins. Both the `refund.processed` webhook and the
  reconciliation refund pass make the same call, so the clawback happens once whichever arrives first. It debits the
  member's wallet with a compensating ledger entry (`coin-purchase:{id}:refund:{refund_id}`). Existing ledger rows are
  never deleted or edited.
- The wallet never goes negative. If the member has already spent the coins, the unrecovered part is recorded as a
  shortfall. The hosts who were paid with those coins are put on hold for admin review. Earnings are not deducted
  silently.
- `refund.failed` marks the local refund failed and releases its reservation. Coins are not touched.
- The refund policy (who is eligible, how much) is the owner's decision. The system has no automatic refund rules.

### 9.2 Disputes (chargebacks)

- `payment.dispute.created`, `under_review` and `action_required` are open states. They pause the buyer's coin
  spending and hold hosts paid from that purchase.
- `won` resumes spending when no other open dispute remains. `lost` keeps the holds.
- `closed` changes nothing automatically. An admin decides what follows.
- Late events never reopen a decided dispute.
- The dispute state is shown in the admin payment detail and timeline.

Admins make every money decision about a dispute. No coins are clawed back automatically for a dispute.

## 10. Google Play and mobile

### 10.1 Current state

- **Android Razorpay is OFF.** Three switches must all be on before an Android member can buy coins through Razorpay:
  the server flag `RAZORPAY_ANDROID_ENABLED=true`, the server flag
  `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED=true` (only after enrolment), and the app build flag
  `--dart-define=LUVZY_RAZORPAY_CHECKOUT=true`.
- **iOS Razorpay is OFF.** Apple's App Store rules for digital goods apply. This is an owner decision.
- The server contract for an external transaction token is in place (`external_transaction_token` on order creation).
- The external transaction reporter is built (`payments:report-play-external-transactions`, every 15 minutes, only when
  `GOOGLE_PLAY_BILLING_ENABLED` and `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED` are both `true`). It is not verified
  against a real Play Console report yet, and it is blocked until a tax region fallback is set. See
  [google-play-billing.md](google-play-billing.md).

### 10.2 Requirements before Android can be enabled

Do not enable Android until the owner confirms each item. Do not mark any item done based on assumptions.

1. Enrol in **User Choice Billing** for India in Play Console (Monetization settings, alternative billing). Play must
   approve the enrolment.
2. Integrate Play Billing Library 5.2 or later with user choice billing (`enableUserChoiceBilling`,
   `UserChoiceBillingListener`) and pass the `externalTransactionToken` to the backend.
3. Create Play Billing products for the Play option.
4. Report every alternative-billing transaction through the Play Developer API `externaltransactions` endpoints
   (create, and refund for refunds). Google's in-app guide requires reporting within 24 hours. A service account with
   the "Manage orders and subscriptions" permission must do this.
5. Agree the tax split and the user tax address policy (administrative area for India) with the owner.
6. The reporter is implemented (section 10.1). Its remaining blocker is the Indian state for `administrativeArea`, which
   LUVZY does not collect (`GOOGLE_PLAY_EXTERNAL_TX_ADMIN_AREA_FALLBACK`). See [google-play-billing.md](google-play-billing.md).

### 10.3 Never claim approval

Until Google confirms enrolment and the reporting code is built and tested, the documentation, release notes and
store listing must not say Android Razorpay purchases are approved or available.

## 11. Production readiness checklist

Live Mode verdict: **NOT READY** until every box below is checked and the owner has approved in writing.

- [ ] Owner approval for live payments
- [ ] Razorpay KYC and website/domain approval complete
- [ ] Live API keys (`rzp_live_`) set on the server; test keys removed
- [ ] `RAZORPAY_MODE=live`, `APP_ENV=production`, `APP_DEBUG=false`, `RAZORPAY_ALLOW_TEST_IN_PRODUCTION` unset
- [ ] Live webhook entry with its own secret; secret in `RAZORPAY_WEBHOOK_SECRET`
- [ ] Queue worker running under a supervisor
- [ ] Scheduler cron `* * * * * php artisan schedule:run` installed
- [ ] MySQL migrations applied (including the payment tables and the reconcile permission)
- [ ] HTTPS on the public host and an `https` `APP_URL`
- [ ] `TRUSTED_PROXIES` set if behind a proxy or load balancer; never `*`
- [ ] Monitoring or alerts on `/admin/payments/webhooks` (failed events, and pending events whose result is `mode_mismatch`) and on the queue
- [ ] One test refund completed in Test Mode end to end (refund, `refund.processed`, clawback)
- [ ] `COIN_PURCHASES_DUMMY_ENABLED` false or unset
- [ ] Android and iOS switches left off unless section 10 is complete

## 12. Known limitations / owner decisions

- **Admin MFA (SEC-02, resolved 2026-12-01).** Admin sign-in requires mandatory TOTP MFA, and refunds, withdrawals,
  wallet adjustments, payment configuration, exports and role changes require a recent re-check. See `docs/admin-mfa.md`.
- **TRUSTED_PROXIES is required behind a proxy (SEC-03).** Payment rate limits key on `$request->ip()` plus the member
  id; the webhook throttle keys on IP only. Behind a load balancer or CDN without `TRUSTED_PROXIES`, every request
  shares the proxy's IP. Exact settings and the verification command are in section 12.1. Production verification is
  PENDING until real infrastructure exists.
- **`X-Client-Platform` is not a security boundary (SEC-04).** Every bearer-token request is one "mobile app" channel.
  See section 12.2.
- **Authorized payments on closed orders (N-05 residual).** The server never captures a payment on an expired order,
  but Razorpay keeps it authorized until its own auto-refund window. Use manual capture in the Razorpay Dashboard, or
  a short `RAZORPAY_ORDER_EXPIRY_MINUTES`, so a customer is not left with a hold.
- **Webserver body limit.** The webhook controller refuses bodies above `RAZORPAY_WEBHOOK_MAX_BYTES` (256 KiB) with
  `413` before decoding. Also cap the request at the webserver, for example nginx `client_max_body_size 256k;` on the
  webhook location.
- **Reconcile cost.** Expired orders from the last 30 days are polled by `payments:reconcile-razorpay` (oldest
  reconciled first, bounded by `--limit` and `--budget`).

### 12.1 Trusted proxies and client IP (SEC-03)

Laravel resolves the client IP (`$request->ip()`) after `TrustConfiguredProxies`. Only peers listed in `TRUSTED_PROXIES`
(exact IPs or CIDRs, comma-separated) may set `X-Forwarded-For`, `X-Forwarded-Proto` and `X-Forwarded-Port`.
`X-Forwarded-Host` is never trusted. An `X-Forwarded-For` from any other peer is ignored, so a caller cannot dodge a
rate limit by rotating that header. The payment limiters (`wallet-order`, shared by orders and demo purchases, `wallet-verify`,
`wallet-failure`) each apply two limits: one per member and one per member plus that IP, so rotating IPs cannot raise the per-member cap. The webhook stays IP-only at 600 a minute because Razorpay may deliver
from several addresses and the request is unauthenticated until the signature check.

`*`, `**`, `REMOTE_ADDR` and any `/0` range are ignored on purpose, and in production the app logs a critical entry
once per process. An empty `TRUSTED_PROXIES` trusts nothing.

Exact production settings:

| Topology | Setting |
|---|---|
| nginx and php-fpm on the same host, nginx is the public edge | Leave `TRUSTED_PROXIES` empty. php-fpm receives the real client address as `REMOTE_ADDR` through `fastcgi_params`, so there is no proxy to trust. Do not forward a client-supplied `X-Forwarded-For`. |
| nginx on the same host in front of a separate app server that proxies back (reverse proxy to php over HTTP, or an app container) | `TRUSTED_PROXIES=127.0.0.1` (or the nginx container address) and nginx sets `proxy_set_header X-Forwarded-For $remote_addr;` (overwrite, not `$proxy_add_x_forwarded_for`) plus `X-Forwarded-Proto $scheme`. |
| Load balancer with fixed addresses | `TRUSTED_PROXIES=<LB_IP_OR_CIDR>[,<LB_IP_OR_CIDR>...]`, the exact private addresses the app sees as `REMOTE_ADDR`. The LB must overwrite `X-Forwarded-For`. The firewall must block direct access to the app. |
| Cloudflare or another CDN in front of the load balancer | List the CDN's published IPv4 and IPv6 ranges explicitly (and the load balancer in between, if any). Refresh them when the provider changes them. Laravel reads `X-Forwarded-For` only; `CF-Connecting-IP` is not used, so make sure the edge forwards the real client as the last untrusted hop in `X-Forwarded-For`. Block direct-to-origin traffic at the firewall. |
| Platform with dynamic, unpublished edge IPs | Last resort: `TRUSTED_PROXIES_ALLOW_ALL=true`. It trusts whichever peer connects (`REMOTE_ADDR`). It is only safe when the app is unreachable except through that edge. It is off by default and logs a warning. Never set it on a host that is reachable directly. |

Verify the configuration without changing anything:

```
php artisan security:check-deployment
php artisan security:check-deployment --assume-production   # staging preflight
```

It reports `APP_ENV` and `APP_DEBUG`, wildcard, `/0` or malformed `TRUSTED_PROXIES` entries, an enabled
`TRUSTED_PROXIES_ALLOW_ALL`, `SESSION_SECURE_COOKIE`, an `https` `APP_URL`, a non-`sync` queue, and (when Razorpay is
enabled) `RazorpayClient::configurationIssues()` plus an `https` `RAZORPAY_BASE_URL`. It prints setting names only,
never a secret value, and exits non-zero on any problem. Run it after every deploy.

Production verification is PENDING until real infrastructure exists: the settings above are tested in code, but no
proxy or load balancer has been exercised against them. After deploy, send a request through the real edge with a
forged `X-Forwarded-For` and confirm the limiter still counts the real client.

### 12.2 Client platform is not a security boundary (SEC-04)

The `X-Client-Platform` header is declared by the caller, so it cannot gate payments. Token versus session decides the
channel: a session request is the website; every bearer-token request is the single mobile app channel. A new
mobile purchase therefore needs the Android gate (`RAZORPAY_ANDROID_ENABLED` and
`GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED`) and the iOS gate (`RAZORPAY_IOS_ENABLED`) both open, whatever the header
says. The Play `external_transaction_token` is required for every app order. The header is still read for display and
analytics, and `coin_purchases.platform` stores what the app reported; it never widens access. Both mobile gates stay
closed by default, and mobile Razorpay stays disabled.

Enabling Android and iOS separately needs a signal the client cannot forge: Play Integrity (Android) and App Attest
(iOS) attestation bound to the token at issuance. That is a separate future workstream, together with the Google Play
billing work in section 10.
