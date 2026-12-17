# Accounts Analytics runbook

Read-only admin module at `/admin/accounts-analytics`. It never sends a write request to Razorpay, Agora or APITxT.

## Permissions
- `accounts_analytics.view`: page, sync status, alerts. Granted to `super-admin` and `finance-manager` by migration `2026_12_17_000005` and by `AdminAccessSeeder`.
- `accounts_analytics.sync`: Sync Now and acknowledging alerts (no step-up: no money or access change).
- `accounts_analytics.manage`: provider switch and non-secret config (step-up, reason required).
- CSV export: `exports.create` plus step-up plus a reason; audited as `accounts_analytics.exported`; refused above `export_row_cap` (10,000 rows).

## How data flows
1. The scheduler (`routes/console.php`) runs `accounts-analytics:sync <provider>`; the admin button calls the same `AccountsAnalyticsSyncService::request()`.
2. That creates an `account_analytics_sync_logs` row and queues `SyncAccountsAnalyticsProvider`. A second request while one is queued or running returns the active log. A run older than `stale_minutes` (10) is failed as `stale`.
3. The provider writes daily rows to `account_analytics_snapshots` (Razorpay/APITxT: IST day, Agora: UTC day) and may raise alerts in `account_analytics_alerts` (unique `dedupe_key`).
4. Each successful sync bumps the provider's cache version, so tabs show new data at once.

Queue limits: worker `--timeout=80`, `retry_after` 90, so the job timeout is 75 s (`failOnTimeout`, so a killed run reaches `failed()`, is marked failed and counts as a sync failure) and the overlap lock expires after 85 s. A run has a 45 s budget (`sync_time_budget_seconds`) plus at most one provider call: every analytics HTTP client (Agora, Razorpay, APITxT) uses `accounts_analytics.http_timeout` (10 s) and `http_connect_timeout` (5 s), separate from the payment client config. A definitive failure is recorded and not retried; only transient provider errors are released (backoff 30 s, 120 s, max 3 attempts).

## Adding a provider
Implement `Contracts/AnalyticsProvider`, optionally `Contracts/ProvidesOverviewSeries`, and add it to `config('accounts_analytics.providers')` (order = tab order). A class that does not exist is skipped.

## Operations
- `php artisan accounts-analytics:sync [provider] [--days=N]`
- `php artisan accounts-analytics:prune [--sync-log-days=90] [--sms-log-days=365]`
- A provider with failing syncs shows `connection: error` and raises `{provider}:sync_failed` (warning at 2 failures, critical at 5).
- Secrets are read only from existing config (`config/services.php`, `config/agora.php`); none is stored in the settings, state, logs or alerts tables.

## Agora

Source: Agora Console RESTful API, read-only (GET /dev/v1/projects once to find the project by App ID, GET /dev/v3/usage?business=default per UTC month). Basic auth uses AGORA_CUSTOMER_ID / AGORA_CUSTOMER_SECRET. The App Certificate (`sign_key`) in the project list is dropped immediately and never stored or logged. Calls stay under 8 per second; timeouts come from `accounts_analytics.http_timeout` / `http_connect_timeout` (10 s / 5 s). 429 and 5xx are retried by the job; 401/403 (`auth_failed`) and `project_not_found` are not.

Sync: every 3 hours. The first run backfills 90 days, later runs re-pull 35 days, one request per UTC month, newest first. A run that runs out of time returns `partial` and the next run resumes. Usage is stored as daily snapshots (`usage.<field>`, seconds, UTC day, scope = project id).

What is provider data and what is an estimate:
- Provider: minutes per tier (usage seconds / 60 grouped by the field-to-tier map).
- Estimate: standard minutes (tier minutes x ratio), free quota percent, projected month end, usage at list price, billable minutes and cost after the free minutes, INR variants.
- Config: free minutes per month (10,000), ratios (audio 1, HD 4, FHD 9, 2K 16, 2K+ 36), list prices (0.99 / 3.99 / 8.99 / 15.99 / 35.99 USD per 1000 min), overage price, the field-to-tier map (an assumption, Agora does not document it), usd_to_inr (empty = rupee figures unavailable).
- The field-to-tier map is saved whole: fields added or removed in the settings dialog persist (field names: letters, digits, underscore; tiers from the allowed set). Other nested settings (ratios, prices) merge key by key.
- Overview charts show a day that was never synced as a gap (null), never as zero; an unconfigured provider contributes no series.
- Agora has no billing API and no remaining-quota API: "actual billed" is always unavailable (see the Agora Console invoice).
- App calls come from call_sessions (IST days, completed = answered and ended) and are a separate source.

Quota alerts: when the package is "free", the month-to-date (UTC calendar month) estimate raises `agora:quota:{50|75|90|100}:{YYYY-MM}` (info, warning, warning, critical). Each key opens once per month; earlier months resolve themselves. A paid package has no quota alerts.

Export datasets: agora_daily (minutes per tier and estimated standard minutes per UTC day), agora_calls_daily (app calls per IST day).

## Razorpay

Data comes straight from the Razorpay API (GET only). The module never creates an order, captures a payment or issues a refund.

How it works
- Sync (every 30 minutes with a 3-day window, nightly with --days=35) reads payments, refunds and settlements for each IST day and stores one row set of daily totals per mode (test or live). Amounts are integer paise. No per-payment copy is stored.
- A run makes at most 60 API calls and stops after the 45 s time budget. An unfinished day is discarded and the run ends as "partial". A transient Razorpay error (429 or 5xx) after at least one finished day also ends the run as "partial" and keeps that progress; with nothing finished the run fails as before. The next run re-syncs the recent window and then continues the backfill just before the cursor (state.backfilled_from, per mode). The backfill goes back backfill_days (default 90).
- Resync cursor: any run (a `--days=N` run or a 30-minute run with the configured `resync_days`) that stops partway through its resync range stores `resync_resume_date`, `resync_until_date` and `resync_mode` (IST dates, so the cursor stays right across midnight) in the state. The next scheduled run re-reads today and yesterday, continues the pending days from the cursor, then moves on to the backfill; a window of its own that is already past the cursor is re-read in full first. An explicit `--days` run ignores the cursor and starts its own range; a shorter explicit run leaves a longer pending cursor in place. The cursor is cleared when the range is done; a cursor from another mode is ignored. So a nightly 35-day resync, or a raised `resync_days` such as 30, finishes over a few runs even though it needs more than the 60-call cap. Live transactions use a cache lock that lasts as long as the worst-case fetch (pages x HTTP timeout + 10 s). The provider clients never follow redirects: a 3xx fails the sync (`unexpected_response` for APITxT, `provider_error` for Razorpay and Agora).
- Payment volume is revenue. Gateway charges are the fee Razorpay reports on captured payments; they already include GST, which is shown as "of which" and never added on top. If the API reports no fee, the figure is unavailable, not zero.
- Settlements come from the API. Test mode has none.
- Reconciliation compares Razorpay captured payments with credited coin purchases of the same mode, per IST day. A day that was never synced has no difference.
- The transactions table is fetched live from Razorpay (newest first, at most 1000 rows, at most 31 days) and cached for 5 minutes. A cache miss takes a lock per range (one live fetch at a time) and counts against a global limit of `transactions_live_per_minute` (20) live fetches per minute across all admins; over the limit the answer is 503 with code `rate_limited`. Email and phone are masked. The member name needs users.view and the local purchase needs payments.view.

Alerts
- razorpay:failure_rate:{IST date}: at least failure_min_attempts attempts (captured + failed) and a failure rate above failure_rate_pct.
- razorpay:unusual_refunds:{IST date}: at least refund_alert_min_count refunds and either refund value at or above refund_alert_pct of captured volume, or a count above refund_alert_multiplier times the trailing 14-day mean (needs 3 synced days).

Errors of the live table: 422 for invalid filters, 503 {message, code} when Razorpay is not configured, unreachable, rate limited, rejects the credentials or fails.

Exports: razorpay_daily, razorpay_reconciliation, razorpay_transactions (live, masked, 31 days at most).

## APITxT

APITxT has a Balance API and an OTP delivery webhook, and nothing else: there is no SMS list or report API. Everything except the balance comes from LUVZY's own `sms_send_logs` table.

Sources
- Balance: `POST {APITXT_BASE_URL}{APITXT_BALANCE_ENDPOINT}` with the key as the `authkey` form field (checked live: the header form the APITxT docs show answers 400) (source `provider`). It is called hourly by `accounts-analytics:sync apitxt` and by "Sync now". A daily snapshot (`balance`) feeds the balance history. Only INR and USD balances are shown. A balance without a currency is shown as INR with a note that the currency was assumed; any other currency makes the balance and cost figures unavailable (reason given) and writes no snapshot. All APITxT figures count only `sms_send_logs` rows with provider `apitxt` (Twilio rows are excluded). HTTP 401 means auth_failed, 403 forbidden_or_ip_not_whitelisted, 5xx and timeouts are transient, and HTTP 200 with a non-success status is an error.
- SMS sent / send failed: counted from `sms_send_logs`, written by the OTP sender (source `app`). Demo mode writes nothing.
- Cost: the `data.cost` APITxT returns per send (source `billed`). "Net SMS cost" excludes messages reported as failed, because APITxT refunds failed deliveries (source `estimate`). "Balance consumed" is deliberately not shown, since top-ups are unknown.
- Delivery (delivered / failed / pending / unknown, delivery rate): from the webhook, stored on the existing rows. Without `APITXT_WEBHOOK_TOKEN` the tab shows a note and rows stay pending.

Setup
1. Set `APITXT_AUTH_KEY` and `APITXT_WEBHOOK_TOKEN` (32+ random characters, for example `openssl rand -hex 32`).
2. In the APITxT dashboard set the OTP delivery report URL to `https://<api-domain>/api/v1/sms/apitxt/delivery-reports/<token>`.
3. If APITxT restricts API access by IP, whitelist the server IP, or the balance sync shows `forbidden_or_ip_not_whitelisted`.

Alerts (editable thresholds in Settings; defaults 200 / 500 / 3 / 50)
- `apitxt:low_balance`: balance below `low_balance_threshold` (critical at 0 or less); resolves when it recovers.
- `apitxt:high_usage:{IST date}`: today's sent count above `daily_sms_threshold`.
- `apitxt:unusual_usage:{IST date}`: today's count at least `unusual_min_count` and above `unusual_multiplier` times the mean of the previous 7 days that had sends (needs 3 such days).
Alerts are evaluated after each hourly balance sync.

Privacy and security
- Rows hold a phone HMAC and the last 4 digits only, never the OTP, the full number or the auth key. The tab, logs and CSV show `••••••1234`.
- The webhook has no signature (APITxT documents none). The secret token in the URL is the only credential and appears in web server access logs. Rotate it in `.env` and in the APITxT dashboard if those logs leak. The webhook can only update delivery fields of existing rows, never create them. Body rules: the path skips string trimming and empty-to-null conversion (like the Razorpay webhook), the token is checked before any input is read, a body over 256 KB (by `Content-Length` or by the real size, or a `data` field over 256 KB) and any `multipart/form-data` request answer 422.
- Retention: `accounts-analytics:prune` deletes `sms_send_logs` older than 365 days (`--sms-log-days`).
