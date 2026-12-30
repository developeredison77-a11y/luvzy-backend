# Google Play Billing (coin packs and India user choice billing) — operator and developer guide

> **Launch decision (owner, 2026-12-29):** the Android app sells coins through Google Play Billing only. No alternative
> billing: release builds ignore `LUVZY_USER_CHOICE_BILLING` and `tool/build_android_release.sh` refuses it (section 15).
> The user choice parts of this guide (A1, Q2, section 3.2, the enrolment step) describe code kept for debug and
> profile builds only. Live Razorpay keys alone never turn them on in a release build: that needs a new owner decision
> and a code change.

Status: **work not yet verified on a real device or a real Google Play Console purchase.** The backend
and app code is written; the automated tests cover fakes and SQLite only. Do not enable `GOOGLE_PLAY_BILLING_ENABLED`
in production, and do not publish an Android release built from this work, until the checks in sections 13 and 16
are done and the owner has approved them.

This guide describes what the code does today. It was written from the code in `app/Services/Payments/GooglePlay/`,
`app/Http/Controllers/Api/PlayBillingController.php`, the commands and schedules listed in section 10, and the app
files under `lib/modules/wallet/` and `android/app/src/main/kotlin/`. Where the planning document disagreed with the
code, the code is described here.

Nothing in this guide is a secret. Replace every `<PLACEHOLDER>` with your own value. Keep the service account key
outside `public/` and out of git, chat and logs.

## 1. Overview and owner decisions

LUVZY sells coin packs in the Android app. Google requires digital goods sold in an Android app to go through Google
Play Billing. The integration has two paths:

- **Play path (default):** the app buys a one-time in-app product (`coins_<code>`) through Google Play. The server
  verifies the purchase with the Google Play Developer API, credits the coins once, then consumes the purchase at
  Google.
- **User choice path (India, alternative billing):** Google Play's user choice dialog lets the member pick LUVZY's own
  billing (Razorpay) instead. Razorpay runs as before, and LUVZY reports each such purchase to Google as an external
  transaction.

Owner decisions that the code implements (binding):

| Decision | Where it is enforced |
| --- | --- |
| A1 (superseded 2026-12-29: not in release builds): Play Billing and Razorpay side by side in India. Razorpay stays in **test** mode until the owner approves live keys. Razorpay test-mode orders are never reported to Google. | `ExternalTransactionReporter::shouldReport()` (live rows only); `CoinPurchaseService::settleWithOutcome()` sets `play_report_status = test_mode` for test rows. |
| Play prices start equal to the website `coin_packages` prices. The owner changes them in Play Console later. Prices are GST-inclusive (18%). | Operator checklist, section 14. The server reads the price from Google's order total, not from the Play Console. |
| Coins per pack, coin value and host earnings do not change. | Unchanged code paths. |
| The welcome pack is also a Play product. The server allows the first purchase only. | `CoinPurchaseService::createPlayOrder()` uses the same first-purchase eligibility as Razorpay orders. |
| Referral: verified Play purchases count toward the ₹500 threshold (verified paid amount, INR). Refunds and voids reverse them. | `ReferralQualification::compute()` (section 8). |
| Test purchases: the **production server refuses every Play test (license-tester) purchase**, whatever the account, purchase method or `GOOGLE_PLAY_ACCEPT_TEST_PURCHASES` says (owner decision after review round 1, replaces Q1). Local, staging and testing keep accepting them as `mode = test`. Live purchases: only production (and the automated `testing` environment) accepts them; staging, local and any unknown `APP_ENV` accept license-tester purchases only. | `GooglePlayPurchaseService::process()` (test allowlist `local`, `testing`, `staging`; live allowlist `production`, `testing`); section 7. |
| Q2 (superseded 2026-12-29: Play-only, no alternative billing in release builds): the production app is Play-only until the owner approves Razorpay live keys. The user choice path needs both the app flag and the server flag (section 15). | `LUVZY_USER_CHOICE_BILLING` and `payments.play_billing.alternative_billing`. |
| Append-only money: never modify or delete coin transactions, payment records or ledger entries. No destructive migrations. | The migration only adds columns; refunds and voids go through `RefundSettlementService`. |

## 2. Components

| Area | Files |
| --- | --- |
| Google API client | `app/Services/Payments/GooglePlay/GooglePlayClient.php`, `GooglePlayApiException.php` |
| OAuth token (service account, `androidpublisher` scope) | `GooglePlayAccessTokenProvider.php`, `Contracts/PlayAccessTokenProvider.php` |
| Identifiers (account id, profile id, product id) | `GooglePlayIdentity.php` |
| Verify, credit, consume, reconcile | `GooglePlayPurchaseService.php` |
| Voided purchases (refunds and chargebacks) | `GooglePlayVoidedPurchaseService.php` |
| External transaction reporting (user choice) | `ExternalTransactionReporter.php` |
| Order creation | `CoinPurchaseService::createPlayOrder()` |
| HTTP | `app/Http/Controllers/Api/PlayBillingController.php`, `app/Http/Requests/Api/Wallet/VerifyPlayPurchaseRequest.php`, `WalletController` (`playBillingPayload()`) |
| Commands | `payments:reconcile-google-play`, `payments:sweep-google-play-voided`, `payments:report-play-external-transactions` |
| Deploy check | `security:check-deployment` (`checkGooglePlayBilling()`) |
| Schema | `database/migrations/2026_12_23_000001_add_google_play_billing_columns_to_coin_purchases.php` |
| Config | `config/services.php` key `google_play`; `.env.example` |
| Routes | `routes/api/member.php` (names `api.wallet.play-orders.store`, `api.wallet.play-purchases.store`); schedules in `routes/console.php` |
| Referral | `app/Services/Referrals/ReferralQualification.php` |
| Admin | `app/Services/Admin/CoinPurchaseReportService.php`, `app/Http/Controllers/Admin/CoinPurchaseController.php` |
| App | `lib/modules/wallet/**` (`play_*` files, `purchase_bloc.dart`), `android/app/src/main/kotlin/**/PlayBillingChannel.kt` (Google Play Billing Library 8.3.0), `lib/core/config/app_env.dart`, `tool/build_android_release.sh` |

## 3. Purchase flow

### 3.1 Play path (purchase in the app)

```
App                          LUVZY API                              Google Play Developer API
 |  GET /wallet                 |                                          |
 |  -> payments.play_billing    |                                          |
 |     enabled = true           |                                          |
 |  GET /wallet/packages        |                                          |
 |  -> play_product_id per pack |                                          |
 |                              |                                          |
 |  POST /wallet/play/orders    |                                          |
 |  {package_id, idempotency_key}                                          |
 |  -> 201 order + play{product_id,                                        |
 |       obfuscated_account_id, obfuscated_profile_id}                     |
 |  launch Play sheet with the two obfuscated ids ----------------------------------->  user pays
 |  <-- PURCHASED or PENDING (purchase token, order id)                    |
 |  POST /wallet/play/purchases {purchase_token, product_id}               |
 |                              |-- productsv2 tokens/{token} ------------>|
 |                              |<- purchase state, account + profile ids -|
 |                              |-- orders/{orderId} (amount) ------------>|
 |                              |  check identity, product, token, quantity,
 |                              |  test policy; lock row, attach token;
 |                              |  credit (ledger key coin-purchase:{id});
 |                              |  COMMIT                                  |
 |                              |-- purchases/products/{id}/tokens/{t}:consume ->|
 |                              |  set play_consumed_at                    |
 |  <- 200 order, wallet balance, consumed=true                            |
```

Pending purchases (cash, delayed payment) return `202` and the row stays `processing`; the reconcile command settles
them later. A cancelled purchase returns `422 purchase_cancelled`.

### 3.2 User choice path (Razorpay inside the app, India)

1. The app connects with the user choice dialog enabled (only when `LUVZY_USER_CHOICE_BILLING=true` in a debug or profile app build; release builds never offer this path, see section 15).
2. The member picks LUVZY's billing. Google returns an external transaction token to the app.
3. The app calls the existing `POST /wallet/orders` with `external_transaction_token`. The row keeps the token
   encrypted (`play_external_transaction_token`).
4. Razorpay checkout, verification and webhooks run as documented in [razorpay-integration.md](razorpay-integration.md).
5. On settle, live Razorpay rows with a token get `play_report_status = pending` (test rows get `test_mode`).
6. `payments:report-play-external-transactions` (every 15 minutes) calls `externalTransactions.createexternaltransaction`
   with the pre-tax and tax split, and marks the row `reported` or `failed`.

### 3.3 Voids and refunds (after the sale)

`payments:sweep-google-play-voided` (daily) reads the voided-purchases report and applies each void through the same
refund service that Razorpay refunds use (section 9).

## 4. API contract

All member endpoints use the same authentication and middleware as `/wallet/orders`.

### 4.1 `GET /wallet` (additions)

`data.payments.play_billing` (Play billing state for this request):

```json
"play_billing": {
  "enabled": true,
  "alternative_billing": false,
  "obfuscated_account_id": "<64 hex characters>"
}
```

- `enabled` is `true` only for an Android app request (not the website, not iOS) while `GooglePlayClient::isConfigured()` is true
  (`GOOGLE_PLAY_BILLING_ENABLED`, package name and a readable service account file).
- `alternative_billing` is `true` only when all of these hold: Android app request, Razorpay accepts new payments on Android,
  `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED=true`, and the Razorpay sideload test checkout is not active.
- `obfuscated_account_id` is `null` while Play billing is off. The planning document listed only `enabled` and
  `alternative_billing`; the extra field is in the code.

### 4.2 `GET /wallet/packages` (addition)

Each package has `play_product_id`, for example `coins_welcome_pack` for the code `welcome-pack`.

### 4.3 `POST /wallet/play/orders`

Request: `package_id` (int), `idempotency_key` (string). Throttle `wallet-order`.

| Status | Body | When |
| --- | --- | --- |
| 201 | `{"data": {"order": {...}, "play": {"product_id", "obfuscated_account_id", "obfuscated_profile_id"}}}` | New or replayed order. `obfuscated_profile_id` is `lvz_cp_<coin purchase id>`. |
| 403 | `{"reason": "play_billing_disabled"}` | Website request, iOS request (`X-Client-Platform: ios`), or Play billing not configured. Play is for the Android app only. |
| 409 | `{"reason": "order_expired"}` | Replayed key that expired, was credited, or already has a purchase token. Start a new order. |
| 429 | `{"reason": "payments_paused", "retry_after": n}` | Fraud pause for this member. Also sends `Retry-After`. |
| 422 | validation | Unknown package, not available to this member (for example a second welcome pack), or the client sent `external_transaction_token` here. |
| 503 | | Listed in the planning document. `createPlayOrder()` never throws the exception that maps to it, so it is effectively unreachable for Play orders today. |

### 4.4 `POST /wallet/play/purchases`

Request: `purchase_token` (string, 20 to 1024 characters, `^[A-Za-z0-9_][A-Za-z0-9._:-]{19,1023}$`: no leading dot or dash), `product_id` (string). Throttle `play-verify`: 10 a minute per member, 10 a minute per member and IP. A separate global budget of 600 a minute across all members (protects the Google API quota) is spent in `GooglePlayPurchaseService::verify()` only after the quota guard passes, right before the Google call, so refused requests do not drain it; when it is exhausted the request gets `502 play_unavailable` without a Google call. `wallet-verify` stays Razorpay-only. The token is never echoed back and
never logged.

Quota guard: Google is called only for a member who has a `google_play` order that can still take a token (`created`, `processing`, or `expired` for less than 3 days, none carrying a token yet) or an order that already holds this very token (a credited one included, for the consume retry). Anyone else gets `purchase_mismatch` without a Google call, a log line and no alert.

| Status | `reason` | Meaning | Client action |
| --- | --- | --- | --- |
| 200 | (none) | Credited. Body: `{"data": {"order", "wallet": {"balance"}, "consumed": bool}}`. | Refresh wallet. `consumed=false` is not an error: the server retries. |
| 202 | (none) | Pending at Google. Body: `{"data": {"order"}}`. | Wait; recovery will check again. |
| 403 | `play_billing_disabled` | Website request, iOS request, or Play billing not configured. | Hide Play. |
| 422 | `purchase_mismatch` | Account, profile, product, or an existing token does not match this member's order, Google has no such purchase (400, 404 or 410), or the member has no open Play order (quota guard, no Google call). | Show error; no retry. A real mismatch raises a deduplicated `play_mismatch` alert; an unknown token only writes a log line (section 5.3). |
| 422 | `purchase_cancelled` | Google reports the purchase cancelled. The order is marked failed. | Show message. |
| 422 | `quantity_unsupported` | Quantity other than 1. | No retry. |
| 422 | `test_purchase_refused` | License-tester purchase on production or any environment outside `local`, `testing` and `staging` (always), or on those while `GOOGLE_PLAY_ACCEPT_TEST_PURCHASES=false`. Nothing is credited or consumed; Google refunds an unacknowledged purchase. A row that already carried a token is expired so reconcile stops fetching it. | No retry. |
| 422 | `live_purchase_refused` | A live (non license-tester) purchase on staging, local or any environment other than `production` and `testing`. Checked after the identity, product, token and quantity checks, before any purchase state (a pending or cancelled one is refused too). Nothing is attached to an untouched row, credited or consumed; Google refunds an unacknowledged purchase. A row that already carried a token is expired so reconcile stops fetching it. | No retry. |
| 422 | `order_closed` | The order is closed: a repeat welcome pack (the member already has another credited purchase, also when two welcome orders race: the first to credit wins, the other is refused under the wallet lock), an order row older than 3 days that never had this token attached, or an untouched order whose package was switched off, deleted or changed (coins, price or currency differ from the order snapshot: promo hoarding guard). Nothing is credited or consumed; Google refunds an unacknowledged purchase. A row that already carried a token is expired (never a credited row), so reconcile stops fetching it and raises no `play_grant_delayed` alert. Raises a deduplicated `play_order_closed` alert. | No retry. Start a new order. |
| 502 | `play_unavailable` | Google unreachable, an order total could not be read, or Google answered 401, 403 or another non-definitive error (a credentials or permission problem raises one `play_api_auth` operator alert). Nothing is credited. | Retry later. |

Validation errors for a malformed body return the standard 422 from the request class.

## 5. Data model

Migration `2026_12_23_000001_add_google_play_billing_columns_to_coin_purchases` is additive. It adds three columns to
`coin_purchases`. Its `down()` drops only those three columns and the unique index on the hash.

| Column | Type | Notes |
| --- | --- | --- |
| `play_purchase_token` | text, nullable | Encrypted by the model cast. Hidden from serialization. Never logged. |
| `play_purchase_token_hash` | char(64), nullable, unique | SHA-256 of the plain token. The lookup key for verify and voids. |
| `play_consumed_at` | timestamp, nullable | Set after a successful consume at Google. |

Existing columns reused: `provider` (`google_play` for Play rows, `razorpay` for user choice rows), `provider_payment_id`
(Google order id for Play rows), `mode` (`live` or `test`; `null` on a new Play order until verified), `platform`
(`android`), `amount_minor` and `currency` (from the Google order total), `play_external_transaction_token` (encrypted),
`play_external_transaction_id` (`lvz_cp_<id>`, unique), `play_report_status`, `play_reported_at`,
`play_report_attempts`, `play_report_error`.

### 5.1 `play_report_status` values (Razorpay user choice rows)

| Value | Meaning |
| --- | --- |
| `pending` | Live row with a token, waiting for the report command. |
| `reported` | Google accepted the external transaction (or already had it: 409 confirmed by GET). |
| `failed` | Not reported. An admin alert `play_report_failed` is opened once per purchase. |
| `test_mode` | Razorpay test-mode row. Never reported. |
| `sideload_test` | Order made through the debug sideload test checkout. Never reported. |
| `null` | Website order, or a row without a token. |

`play_report_error` values:

- `missing_tax_region`: `GOOGLE_PLAY_EXTERNAL_TX_ADMIN_AREA_FALLBACK` is empty, so the required
  `userTaxAddress.administrativeArea` cannot be sent. This does not count as an attempt. The row is retried
  automatically once the fallback is set.
- `missing_tax_settings`: the `tax.customer_sale_percent` setting has no value, or `tax.customer_sale_basis` is not
  `inclusive` or `exclusive`, at `paid_at`, so the tax split is unknown. Nothing is sent to Google (no guessed split). This
  does not count as an attempt. The row is retried automatically once both settings are configured.
- `token_unreadable`: the stored external transaction token could not be decrypted (for example after an `APP_KEY`
  change).
- Google's `error.status` string when Google returns one (only `A-Z` and `_`, up to 64 characters), `http_<status>`
  when it does not, `network` for connection failures, or `client_error` for other client-side failures.
- After `GOOGLE_PLAY_REPORT_MAX_ATTEMPTS` retryable failures the row becomes `failed` with the last code.

### 5.2 Coin purchase statuses for Play rows

Play rows use the normal statuses: `created` (order issued, no token yet), `processing` (token attached, verification or
credit in progress, or pending at Google), `paid` (credited), `failed` (cancelled at Google), `expired` (abandoned).
`refunded` and `partially_refunded` are set by the refund service after a void. Credited statuses are
`paid`, `refunded` and `partially_refunded`.

### 5.3 Payment alerts

| Rule | Raised when | Dedupe |
| --- | --- | --- |
| `play_mismatch` | A verify or reconcile finds a real identity, order or product mismatch. An unknown token (Google 400, 404 or 410) and a member without an open Play order are **not** mismatch events: they write a log line (no token) and no alert or security-log row. | One open or acknowledged alert per member per 60 minutes; later events raise its `count` and `last_seen_at`. A resolved alert does not swallow a new one. |
| `play_grant_delayed` | A Play purchase is still not credited an hour after it was created. | One open or acknowledged alert per purchase. |
| `play_report_failed` | An external transaction report ends `failed` (including `missing_tax_settings`). | One open or acknowledged alert per purchase. |
| `play_order_closed` | Verify or reconcile refused a closed order (repeat welcome pack, a row older than 3 days without this token, or an untouched order whose package was switched off or changed). | One open or acknowledged alert per purchase. |
| `play_api_auth` | Google answered 401 or 403, or the access token could not be obtained (unreadable or invalid service account file, `invalid_grant`; a plain network error does not count): the service account or its permissions are wrong. Operator problem, not a purchase problem. | One open or acknowledged alert at a time (no member, no purchase). |
| `play_void_sweep_failed` | The voided-purchases report could not be read. | One open or acknowledged alert at a time. |
| `play_void_unmatched` | A Google Play refund (void) matches no local purchase. Balances and refunds are not touched; the order id is in the log line. | One open or acknowledged alert at a time (no member, no purchase); each new void raises its `count` once. A void is remembered for 31 days by a cache key holding only a SHA-256 hash of its order id (or of its token hash), so the daily 30-day sweep does not count it again or reopen a resolved alert. Limits: clearing the cache counts voids still in the window once more; a void with neither order id nor token counts on every sweep. |

## 6. Idempotency and consume order

- **Order replay:** `(user, idempotency_key)` returns the same row. A replay whose row already has a token, or is
  credited, returns 409 `order_expired` so the member cannot start a second billing flow for it.
- **One token, one row:** the hash is unique. Verify refuses a token that belongs to another row, and refuses a row that
  already carries a different token.
- **Credit idempotency:** the credit goes through `CoinPurchaseService::settleWithOutcome()` with the ledger key
  `coin-purchase:{id}` and a unique `provider_payment_id`, so a repeated verify or reconcile cannot credit twice.
- **Consume only after the credit commits:** `consumeIfNeeded()` runs after `settleWithOutcome()` returns. If the
  consume fails, the coins stay credited, `play_consumed_at` stays `null`, and `payments:reconcile-google-play`
  retries every 5 minutes. A consume failure is logged with the purchase id and exception class only.
- **Why this order:** consuming first and then failing to credit would take the member's payment with no coins. Crediting
  first means the worst case is an unconsumed purchase that is retried.
- **Token attached before the order read:** after the identity, product, quantity, test, live and closed-order checks, a PURCHASED
  purchase gets its token, hash and `processing` status (also for a young `expired` row) before the Orders call. If Orders
  fails, reconcile retries it and `play_grant_delayed` can fire.
- **Closed and stale rows:** a repeat welcome pack, a row created more than 3 days ago that never had this token attached, or
  an untouched row (no token yet) whose package is now inactive, deleted or differs from the row's snapshot (total coins,
  price, currency) is refused (`order_closed`) without attaching, crediting or consuming. Credited rows and rows already
  carrying this token are unaffected by the package checks. A young `expired` row (app killed mid-purchase) stays creditable.
  A refused row that already carries a token is expired under its lock (never a credited one).
- **Welcome race:** `CoinPurchaseService::settleWithOutcome()` locks the purchase row, then takes the member's coin wallet lock for a `google_play` row (before any plain read), then
  re-checks the repeat-welcome rule with a plain read: every credit commits while holding the wallet lock, so the read sees it.
  There is no row-scan `FOR UPDATE`; lock order stays purchase row, then wallet. Two welcome orders verified at the same moment therefore credit
  exactly one; the loser returns `welcome_repeat_refused`, which verify maps to `order_closed` (not credited, not consumed).
  Razorpay keeps its alert-and-credit behaviour (the money is already taken).
- **Locks:** the Google read happens without a database lock. Short locked transactions attach the token and amount.
  The credit relocks the row. Lock behaviour on MySQL is not proven by the automated tests (section 16).
- **Undecryptable token:** if the stored token cannot be decrypted (rotated `APP_KEY`), reconcile treats the row as
  having nothing to verify and reports a mismatch.

## 7. Test and live purchases policy

- Google license-tester purchases carry `testPurchaseContext.fopType = TEST`. The server reads it from its own `productsv2`
  call with the service account, so the app cannot forge it. License testers are authorised in Play Console under License
  testing. A purchase without this value is live.
- **Live purchases are accepted only in `production` and in the automated test environment (`testing`).** Staging, local and any
  unknown `APP_ENV` refuse them with 422 `live_purchase_refused`, in both the verify and the reconcile path, before anything is
  credited, consumed or acknowledged, so Google refunds the purchase. `GOOGLE_PLAY_ACCEPT_TEST_PURCHASES=false` on staging
  therefore refuses every Play purchase there. A real server must never run with `APP_ENV=testing`;
  `security:check-deployment` reports it when billing is enabled.
- **Production always refuses them** (owner decision after review round 1). The server uses an allowlist:
  `app()->environment(['local', 'testing', 'staging']) && GOOGLE_PLAY_ACCEPT_TEST_PURCHASES`, in both the verify and the reconcile
  path. Production and any unknown or misspelled `APP_ENV` (for example `prod`) therefore refuse (fail closed). A refusal is
  422 `test_purchase_refused`: nothing is credited, and nothing is consumed, so Google refunds the
  unacknowledged purchase; a row that already carried a token is expired so reconcile stops fetching it. This holds regardless of
  the tester account, the purchase method or the env flag. `security:check-deployment` reports a problem when billing is
  enabled and `APP_ENV` is not one of `local`, `testing`, `staging`, `production`.
- Local, staging and testing accept them while `GOOGLE_PLAY_ACCEPT_TEST_PURCHASES` is `true` (the default). They are stored as
  `mode = test` and `play_report_status = test_mode`, never count for referral in production and never reach Google as
  external transactions. Set the flag to `false` to refuse them there too.
- Legitimate live purchases on production are unaffected: they credit exactly as before.
- For a test purchase with no order, the price is the package price snapshot on the row. A live purchase without a readable
  order total is retried (502), never credited with a guessed amount.

## 8. Referral rule

`ReferralQualification::compute()` counts, per referred member:

- Razorpay rows (as before), and
- Play rows with `provider = google_play` and `currency = INR`,

in each case with a status of `paid`, `partially_refunded` or `refunded`, a `paid_at`, a provider payment id, the current
mode, and not the sideload test checkout. In production the mode is always `live`, so Play test purchases never count.
The counted amount is `amount_minor - refunded_minor` (never below zero), less pending refunds and disputes as before.

A void (section 9) reduces `refunded_minor`, which reduces the counted amount.

Since 2026-12-23 reaching the threshold only creates a reward that waits for admin approval (Razorpay and Play alike);
the coins are credited when an admin approves it. The friend's purchase is never delayed by this. `referrals:reconcile`
also sweeps Play INR purchases.

Known gap: Play purchases send no payer risk signals, so the shared-payer checks that run on Razorpay payments do not
see them (section 16).

## 9. Voids and refunds

- The sweep reads `purchases.voidedpurchases.list` with `type=0` (in-app products), a start time of
  `now - min(GOOGLE_PLAY_VOIDED_LOOKBACK_DAYS, 30) days + 10 minutes` (default 30; the window never exceeds Google's 30 days and starts 10 minutes inside it), 1000 entries per page, up to 50 pages per run, following
  `tokenPagination.nextPageToken`.
- Each entry is matched first by the SHA-256 of its purchase token, then by `orderId` against `provider_payment_id`.
- A matched void is applied with `RefundSettlementService::applyProcessedRefund()` and the refund id `gpv:<orderId>`.
  A re-run therefore never claws back twice (reported as "already applied"). Coins are clawed back proportionally by the
  existing refund service. Every Play order is quantity 1, so every void is a full refund of `amount_minor`.
- If the row is not credited yet, the refund is deferred, not lost.
- A void with no matching row is logged (order id only), counted as `unmatched` and raises the deduplicated `play_void_unmatched` alert (section 5.3). Nothing is clawed back.
- If the report cannot be read (any API error), the sweep stops, raises one deduplicated `play_void_sweep_failed` alert and the
  command exits with failure.
- Play refunds are **not** started from LUVZY. Refund in Play Console. The sweep brings the result back.

## 10. Schedules

The reconcile and void-sweep schedules and commands gate on `GooglePlayClient::hasCredentials()` (package name and a readable
service account file), **not** on `GOOGLE_PLAY_BILLING_ENABLED`, so purchases already paid for still settle, and voids still claw
back, after billing is switched off. New orders, verification and the wallet `play_billing` payload still need
`GOOGLE_PLAY_BILLING_ENABLED=true` (`isConfigured()`). The external transaction report needs billing enabled, the enrolment flag
and `isConfigured()`. Each command also checks its own configuration and exits without changing anything when it is not met.

| Command | Schedule (server time, `routes/console.php`) | What it does |
| --- | --- | --- |
| `payments:reconcile-google-play` | every 5 minutes (no overlap, 15-minute lock) | Re-checks Play rows left `processing` with a token (created in the last 4 days); retries consume for `paid` or `partially_refunded` rows that are not consumed and were paid in the last 3 days (refunded rows and older ones are skipped); expires `created` Play orders with no token older than 3 days; raises `play_grant_delayed` for uncredited rows older than 1 hour. Options: `--limit=100`. |
| `payments:sweep-google-play-voided` | daily at 03:20 | Voided-purchase sweep (section 9). Option: `--days=`. |
| `payments:report-play-external-transactions` | every 15 minutes | Reports live Razorpay user choice rows to Google (section 11.2). Option: `--limit=100`. |

Existing Razorpay schedules are unchanged. Note that the Play sweep and the existing `website-auth:prune-otp-challenges`
both run at 03:20. They are independent.

## 11. Pre-tax and tax split (external transactions)

`ExternalTransactionReporter::splitMicros()` reads the tax settings that apply at the purchase's `paid_at`:

- `tax.customer_sale_percent` (percent, up to two decimals). If it has no value at `paid_at`, nothing is sent to Google: the row
  is marked `failed` with `missing_tax_settings`, one `play_report_failed` alert is raised, and the row is retried once the
  setting exists. A configured `0` is a value (zero tax). An unreadable value is treated as 0%.
- `tax.customer_sale_basis` must be `inclusive` (the amount contains the tax and it is split out) or `exclusive` (the amount is
  pre-tax and the tax is added on top). An unset or any other value blocks reporting exactly like a missing percentage
  (`missing_tax_settings`); the basis is never guessed.

Integer micros only. Owner decision: prices are GST-inclusive (18%), so the admin basis must be the inclusive one. Confirm
the `tax.customer_sale_basis` setting before enrolment.

### 11.1 Request body

`externalTransactions` create, with `externalTransactionId = lvz_cp_<coin purchase id>` (letters, digits, `_` and `-`,
no personal data): `originalPreTaxAmount`, `originalTaxAmount` (`priceMicros` as strings, `currency`),
`transactionTime` (UTC, `Y-m-d\TH:i:s\Z`), `oneTimeTransaction.externalTransactionToken`, and
`userTaxAddress` (`regionCode = IN`, `administrativeArea` from the fallback setting).

### 11.2 Reporting rules

- Only rows that are `provider = razorpay`, `mode = live`, platform not website, not sideload test, with a stored token,
  under the attempt limit, and in status `pending` (or `failed` with `missing_tax_region` or `missing_tax_settings` once the
  setting is configured). The command filters this in SQL, so permanently failed rows never use up the batch. Pending rows are
  always loaded and handled first; rows blocked by a missing setting only use what is left of the `--limit` window, and at most
  500 of them are looked at per run, so a pile of blocked rows cannot starve a pending one.
- Google's 409 (already exists) is confirmed with a GET and recorded as `reported`.
- Retryable errors (network, 429, 5xx, 401) count as attempts. Other errors mark the row `failed` at once.
- The report never throws to the caller: the outcome is stored on the row.

## 12. Admin view

- Play rows have their own detail view: provider, mode, Google order id (or "awaiting verification" before a token),
  `play_report_status`, consume time, and whether a token is stored (never the token itself).
- Play rows are **read-only** for refunds and reconcile. The admin refund endpoints refuse them with 422
  "Google Play purchases are refunded in Play Console." The admin view shows the refund and reconcile actions as
  unavailable for Play rows.
- Voids reach the ledger through the sweep (section 9), not through the admin UI.
- The admin summary and CSV export query only `provider = razorpay`, so **Play rows are excluded from those reports**
  (section 16).

## 13. Environment variables

Names and defaults only. Never put key contents or secret values in this guide, tickets or chat.

| Variable | Purpose | Default in code | Production value |
| --- | --- | --- | --- |
| `GOOGLE_PLAY_BILLING_ENABLED` | Master switch for Play billing, verification, reconcile and voids. | `false` | `true` only after the Play Console and service account checks (section 14) |
| `GOOGLE_PLAY_PACKAGE_NAME` | Android application id used in every API path. | empty | `<YOUR_PLAY_PACKAGE_NAME>` (required when billing is on) |
| `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` | **File path** to the service account JSON. Not the JSON content. Must not be inside `public/` or `storage/app/public`. | empty | `<PATH_TO_SERVICE_ACCOUNT_JSON>` (outside public/) |
| `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED` | Owner confirms user choice billing enrolment in Play Console. Gates the Razorpay option and external transaction reporting. | `false` | `true` only after enrolment |
| `GOOGLE_PLAY_API_BASE_URL` | Developer API base URL. Override only for tests. Must start with `https://` while billing is on (deploy check). | `https://androidpublisher.googleapis.com/androidpublisher/v3` | default |
| `GOOGLE_PLAY_TIMEOUT` | Seconds per Developer API call. | `15` | default |
| `GOOGLE_PLAY_ACCEPT_TEST_PURCHASES` | Accept license-tester purchases outside production (section 7). Production ignores it and always refuses. Staging and local refuse live purchases whatever it says, so `false` there refuses every Play purchase. | `true` | ignored (always refused) |
| `GOOGLE_PLAY_VOIDED_LOOKBACK_DAYS` | How far back the void sweep looks. | `30` | `30` |
| `GOOGLE_PLAY_REPORT_MAX_ATTEMPTS` | Retryable failures before an external transaction is marked failed. | `20` | `20` |
| `GOOGLE_PLAY_EXTERNAL_TX_ADMIN_AREA_FALLBACK` | Indian state from Google's fixed list, sent as `administrativeArea`. LUVZY stores only the city, so there is no per-member value. Empty blocks reporting. | empty | owner decision, section 16 (`<STATE_FROM_GOOGLE_LIST>`) |

Razorpay switches for the user choice path are in [razorpay-integration.md](razorpay-integration.md): `RAZORPAY_ANDROID_ENABLED`
and `RAZORPAY_IOS_ENABLED` (both must be `true` for Razorpay on app requests), plus the Razorpay mode and keys.

## 14. Deploy steps

1. Take a full database backup first, with your usual tool. Confirm it restores before you go on.
2. Deploy the code. Keep `GOOGLE_PLAY_BILLING_ENABLED=false` for now.
3. Run the migrations: `php artisan migrate`. Both are additive: `2026_12_23_000001` adds three nullable columns to `coin_purchases`, and `2026_12_23_000002` adds `referral_rewards.play_qualified` (default false).
4. Set the `GOOGLE_PLAY_*` values in the server `.env` (section 13). Put the service account file outside `public/`.
5. Run the deploy check: `php artisan security:check-deployment`. Add `--assume-production` on a staging host. The Play part
   checks only when billing is on: package name set, `GOOGLE_PLAY_API_BASE_URL` starts with `https://`, service account path set,
   file exists and is readable, and not inside `public/` or `storage/app/public`; `APP_ENV` is `local`, `staging` or `production` (`testing` is reported because it accepts live purchases). It does not check enrolment or the fallback area.
6. Clear and rebuild caches: `php artisan config:cache`.
7. Restart workers: `php artisan queue:restart`.
8. Turn billing on: `GOOGLE_PLAY_BILLING_ENABLED=true`, then `config:cache` and `queue:restart` again.
9. Check the first reconcile run: `php artisan payments:reconcile-google-play` prints a summary line.
10. Do not set `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED=true` until the enrolment is confirmed (section 16).

**Never rotate `APP_KEY` casually.** The obfuscated account id is an HMAC keyed with `APP_KEY`, and stored purchase tokens and
external transaction tokens are encrypted with it. After a rotation, in-flight purchases can fail to match and stored
tokens cannot be read.

## 15. App flag

- `LUVZY_USER_CHOICE_BILLING` (app build, read in `lib/core/config/app_env.dart`) is `true` only for the literal value
  `true`, and only outside release builds (debug and profile): release builds ignore it (launch decision 2026-12-29: Google Play Billing only, no
  alternative billing). It switches on the user choice dialog and Razorpay next to Play.
- The release script `tool/build_android_release.sh` accepts only an empty value or `false` for this key, and stops the
  build with an error for anything else, `true` included.
- The server must also return `payments.play_billing.alternative_billing = true`. Both must be on for the Razorpay option
  to appear.
- Play is for the Android app only: an iOS request (`X-Client-Platform: ios`) gets `enabled = false` and 403 on the Play routes.
- Play coin packs do not need this flag. They appear when the server reports `play_billing.enabled = true`.
- The Play Billing Library in the app is `com.android.billingclient:billing:8.3.0` (`android/app/build.gradle.kts`). The app
  never consumes or acknowledges a purchase; the server does. The planned permission change is only
  `com.android.vending.BILLING`; the merged release manifest was checked on 2026-12-23 and adds only that permission.

The app recovers unconsumed purchases app-wide (`PlayRecoveryCoordinator`): on wallet load, on app resume, after a verify
that keeps failing, and when Play reports an already-owned item. It sends only purchases whose obfuscated account id is the
signed-in member's, stops when the session changes, and resets on logout. Coin packs show the Play price, and packs Play does
not sell are disabled.

## 16. Play Console setup checklist

Do these in Play Console. Confirm current menu names in Google's documentation; they are not verified here.

- [ ] Create one **in-app product** per coin pack, with product id `coins_<code>`, where `<code>` is the package code with `-`
      replaced by `_`. Example: code `welcome-pack` becomes `coins_welcome_pack`. The server validates codes as lowercase
      letters, digits and single hyphens.
- [ ] Set each price equal to the website `coin_packages` price for the first release (GST-inclusive). The owner changes
      prices in Play Console later; the server reads the amount from Google's order total.
- [ ] Mark the welcome pack as a product too (first purchase only is enforced by the server).
- [ ] Add license testers (test accounts) for pre-release testing. Local and staging accept only these test purchases and refuse live ones; production refuses test purchases (section 7).
- [ ] Create a service account for the Developer API, link it to the app, and grant it the permissions the Developer API
      needs for the calls this code makes: `productsv2`, `orders`, `products.consume`, `voidedpurchases` and
      `externaltransactions` (confirm the permission names in Google's documentation). Store the JSON key outside `public/`.
- [ ] (Not for launch: Play Billing only, decision 2026-12-29.) Enrol in **user choice billing** for India (alternative billing, Monetization settings). Google must approve it. Until then
      keep `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED=false`.
- [ ] Complete the India alternative billing terms and reporting obligations the owner accepts (reporting within 24 hours).
- [ ] Record the package name in `GOOGLE_PLAY_PACKAGE_NAME`.

## 17. Known gaps and pending owner decisions

These are open. Each one is a real limit of the code as it stands.

1. **India state for external transactions.** Google requires `userTaxAddress.administrativeArea` for India. LUVZY
   stores a city only. `GOOGLE_PLAY_EXTERNAL_TX_ADMIN_AREA_FALLBACK` defaults to empty, so every report is blocked with
   `missing_tax_region` and a `play_report_failed` alert. Owner decision needed: a fixed state for all reports, or
   collecting the state at sign-up. Choose one before enrolment.
2. **No payer risk signals for Play purchases.** The referral shared-payer checks use payment risk signals that Play
   purchases do not produce. A Play purchase can count toward the ₹500 threshold without those checks.
3. **Admin summary and CSV exclude Play rows.** Their queries filter to `provider = razorpay`. Play revenue is visible in
   the coin purchase list only. Owner decision: whether finance reports should include Play rows.
4. **30-day void lookback.** Voids older than the lookback window (at most 30 days) are not seen by the sweep. Voids that
   happen before the window must be checked by hand in Play Console. Owner decision: whether a longer look-back or
   a Real-time developer notification feed is needed.
5. **Concurrency tests are simulated.** `PlayBillingConcurrencyTest` runs interleavings on SQLite in memory with fake Google
   calls. The isolated MySQL race harness (`FinancialMySql*` tests) runs the Razorpay, refund and referral-hold races on real
   MySQL and they pass, but the Play settle path itself (welcome-repeat refusal) has no real-MySQL parallel race yet.
6. **Play purchases are not verified on a device.** No real Play purchase, consume, void or external transaction has been
   made against the live Play Console yet.
7. **Unconsumed purchases.** If consume keeps failing, a credited purchase stays unconsumed at Google. Check Google's own
   policy for unconsumed one-time products before launch. Not verified here.
8. **Order total for test purchases.** A license-tester purchase may have no order at Google. On local and staging the code then
   uses the package price snapshot. Production refuses test purchases, so this never applies there.
9. **Admin deploy check gap.** `security:check-deployment` does not check enrolment or the fallback area.
10. **Unused exception class.** `GooglePlayReportingNotConfigured` is not thrown anywhere. The reporter stores
    `missing_tax_region` on the row instead.
11. **Razorpay live.** Production stays Play-only until the owner approves Razorpay live keys (owner decision Q2).
12. **Tax basis.** Reporting depends on the admin tax settings at `paid_at`. A change to those settings does not change
    already reported rows.

## 18. Verification status

This work is uncommitted. The code paths above were read from the source. The automated tests in
`tests/Feature/GooglePlay/` and the referral and admin tests cover fakes and SQLite. They do not prove behaviour on a
real Android device, a real Play Console purchase, a real void, or a real external transaction report. Those are the
next checks before any release.
