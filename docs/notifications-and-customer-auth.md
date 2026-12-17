# Customer accounts and in-app notifications

## Scope

The website and Flutter app use Laravel for phone OTP sign-in and registration, in-app notification inbox reads, read state, and opt-in preferences. A new phone number must pass OTP verification before the registration form opens. After successful verification, the API issues a short-lived registration token containing ten digits followed by sixteen alphanumeric characters; the database stores only its keyed hash and registration accepts it once. Other prototype activity (profiles, chats, calls, wallet, stories, and payments) remains local/demo data.

## First-time setup

1. Set the web frontend's exact origins in `LUVZY_WEB_ORIGINS` as a comma-separated allowlist, for example `http://localhost:5173`. Do not use a wildcard with credentialed requests.
2. Add the same frontend hosts (including ports) to `SANCTUM_STATEFUL_DOMAINS`, for example `localhost:5173,127.0.0.1:5173`.
3. For local browser development, open both the website and API using the same hostname (`localhost` for both, or `127.0.0.1` for both). For production, use HTTPS and configure the session cookie domain, secure-cookie flag, and `APP_URL` for the deployment's domains.
4. Apply schema migrations using the deployment's normal migration process. These include phone OTP challenges and verified registration proof, a nullable customer email for phone-only accounts, profile text locations and notification/campaign tables. The Cities catalog and its dedicated API/admin module have been removed.
5. Run the Laravel scheduler every minute and a queue worker. The database queue is the project's existing default:

```sh
* * * * * cd /path/to/luvzy-backend && php artisan schedule:run >> /dev/null 2>&1
php artisan queue:work --queue=push,default,push-bulk --tries=5 --timeout=80
```

Queue order matters: `push` carries incoming-call pushes, `default` the automatic notification pushes, and `push-bulk` the campaigns (listed last, so a broadcast never delays a call or a transactional push). Campaign and push jobs time out at 60-80 s, below the queue `retry_after` (90 s). After a deploy that adds notification templates run `php artisan db:seed --class=NotificationTemplateSeeder --force`.

The scheduler creates due campaign runs; the worker writes inbox rows. Both steps are required for immediate and scheduled campaigns. The unique campaign-run and recipient constraints prevent duplicate records on retries.

Scheduled notification commands (`routes/console.php`; check with `php artisan schedule:list`):

| Command | Schedule | Purpose |
|---|---|---|
| `notifications:dispatch-campaigns` | every minute | Queues due campaign runs and expires campaigns past their expiry. |
| `notifications:sweep-stale-pushes` | every 10 minutes | Re-dispatches lost campaign pushes once; marks pushes still `queued`/`sending` after 60 minutes as `failed` (`fcm_error = stale`). |
| `notifications:prune --days=15` | daily 03:40 | Deletes member notifications older than 15 days and `notification_deliveries` rows older than 90 days (`--delivery-days=90`). |

Run any of them by hand with `php artisan <command>`; `notifications:prune` accepts `--days` and `--delivery-days`.

## Push notifications (FCM)

- Config: `FCM_ENABLED` (default `false`; nothing is sent while off), `FIREBASE_PROJECT_ID`, `FIREBASE_CREDENTIALS` (path to the service-account JSON, kept outside the repository), `FCM_PUBLIC_BASE_URL` (optional; falls back to `APP_URL`). See `.env.example`. Never inline credentials in the repository or in a client.
- Pushes are data-only messages (`kind=notif`). The native app builds the notification, so foreground, background and killed states behave the same. Payloads carry only ids, generic text, an optional https image and an allowlisted deep link. They never carry message text, names, phone numbers, amounts, or order/payment ids.
- Push status is `queued`, `sending`, `accepted` (FCM answered 2xx), `failed` or `skipped`. The backend never reports `delivered`.
- Automatic notifications are limited to six types (`new_message`, `incoming_call`, `missed_call`, `purchase_success`, `withdrawal_update`, `account_verification`). Admin switches are at `/admin/notifications/automatic` (`notifications.automatic.manage`). Campaigns and templates are at `/admin/notification-templates` (`notifications.templates.manage`). Seed the 40 default templates with `php artisan db:seed --class=NotificationTemplateSeeder --force` (existing rows, including edited or deleted ones, are never overwritten).
- Device permission: the app reports `notifications_permission` (`granted`, `denied` or `unknown`) with its push device registration, `POST /api/mobile/v1/devices`. Missing values are left unchanged. Denied permission does not block registration or app use.

## Client configuration

- Website: set `VITE_API_BASE_URL` to the Laravel origin when it is not available on the current hostname at port 8002. The browser uses Sanctum's CSRF cookie and credentialed session requests; it stores no bearer token.
- Flutter: pass `--dart-define=LUVZY_API_BASE_URL=https://api.example.com`. Android debug builds default to the emulator host `http://10.0.2.2:8002`; release builds do not enable Android cleartext traffic. iOS and physical devices need a reachable HTTPS origin (or a local HTTPS tunnel).

## Endpoints

- Website OTP: `POST /api/v1/website/auth/otp/request`, `POST /api/v1/website/auth/otp/verify`, `POST /api/v1/website/auth/register`.
- App OTP: `POST /api/v1/app/auth/otp/request`, `POST /api/v1/app/auth/otp/verify`, `POST /api/v1/app/auth/register`.
- Legacy compatibility: `POST /api/v1/auth/register`, `POST /api/v1/auth/login`, `GET /api/v1/auth/me`, `POST /api/v1/auth/logout`.
- `GET /api/v1/notifications` (20 per page, optional category filter, unread metadata). The mobile surface uses the same paths under `/api/mobile/v1/`.
- `PATCH /api/v1/notifications/{id}/read`, `PATCH /api/v1/notifications/read-all`
- `POST /api/v1/notifications/{id}/engagement` with `{"event": "opened" | "clicked", "source": "push" | "inbox"}` (optional `source`). Records the first `opened` or `clicked` time once; returns `{"data": {"event", "recorded"}}`. Another member's notification returns 404. Throttled at 120 per minute.
- `GET /api/v1/notification-preferences` and `PATCH /api/v1/notification-preferences`. Fields: `notifications_enabled` (all in-app notifications and transactional pushes) and `promotional_notifications_enabled` (offers only). Send either or both. Turning off the promotional switch never disables transactional notifications.
- `POST /api/mobile/v1/devices` (mobile only): push device registration, including `notifications_permission`.
- Admin campaign routes are under `/admin/notification-campaigns/*` and require `notifications.templates.manage`. Campaign create also requires recent MFA (`admin.mfa.recent`).
- Admin automatic-notification routes are under `/admin/notifications/automatic/*` and require `notifications.automatic.manage`. Settings, type and override writes also require recent MFA.

Phone registration requires a verified phone, a valid one-time registration token, name, free-text `city`, account type (`boy`/`girl`) and explicit adult consent. Email, date of birth and password are not collected. In-app notification consent is optional and defaults on (`notifications_enabled` defaults to true at registration and on profiles). Campaign recipients must be active and opted in at delivery time. Audiences can be all eligible users, one profile type (`boy`/`girl`), or one searched eligible account. Delivery modes are immediate, once, daily until cancelled, or daily over an inclusive UTC date range. Campaign message copy is snapshotted from its selected template. Existing website and Flutter clients that still depend on a city-options endpoint or `city_id` must be updated before using registration against this API.

## Operational limits

Production OTP delivery requires the configured SMS provider. The app's API URL, web CORS/stateful domains, scheduler, queue worker, and deployed database still require environment-specific setup. Do not run production migrations from this development task.

## SMS OTP providers / APITxT

Laravel generates, stores (HMAC only) and verifies every OTP. The SMS provider only delivers the code.

- Flag: `APITXT_API_ENABLE` (default `false`). Off: nothing about APITxT runs; the local demo code or Twilio is used as before. One change applies to every provider: a failed login send now answers 503 `errors.auth.otp_delivery_failed` instead of a fake 202 challenge, so the member is never told a code is on its way when the provider refused it. On: APITxT delivers real random 6-digit codes and the fixed demo code `123456` is never accepted, even in local/testing with `LUVZY_DEMO_OTP` on. APITxT takes precedence over the demo code and over Twilio.
- Config (`.env.example`, `config/services.php`): `APITXT_AUTH_KEY` (server-side only, never in a client, log or response), `APITXT_BASE_URL` (https only), `APITXT_OTP_ENDPOINT`, `APITXT_OTP_CHANNEL` (`sms`), `APITXT_OTP_TEMPLATE_ID` (optional), `APITXT_OTP_COUNTRY` (`91`, optional), `APITXT_BALANCE_ENDPOINT` (`/api/balance`) and `APITXT_WEBHOOK_TOKEN` (empty disables the delivery webhook). With the flag on and a missing key, a non-https base URL or an empty endpoint, requests answer 503 `errors.auth.otp_unavailable` and nothing is sent.
- Request: one `POST {base_url}{endpoint}` (form-encoded, JSON accepted, 5 s connect and 10 s total timeout, no retries, because a retry could send a second SMS). Fields: `authkey`, `mobile` (10-digit national number when the number starts with the country code, otherwise all digits), `otp`, `channel`, plus `template_id` and `country` when configured.
- Success: HTTP 2xx and a JSON object with `status` of `success`, `ok` or `sent` (any case) or `true`, or `type` of `success`. APITxT can answer errors with HTTP 200 (for example `{"status":"error","message":"Missing mobile"}`), so everything else is a failure: non-2xx (401 `AUTH_FAILED`, 400 `Invalid receiver`), an `error` or unknown status, invalid JSON, timeouts. A live send on 2026-12-17 was accepted by these rules and the SMS arrived. If APITxT changes its success body and real sends start answering 503, check the log line and extend `ApiTxtSmsOtpSender::isSuccess`.
- Failure handling: the challenge row is deleted and one `APITxT OTP delivery failed.` warning is logged with only the HTTP status, provider status and a sanitised provider message (auth key, code, phone removed, digit runs masked), or the exception class. The OTP, the auth key and the phone are never logged. Login `otp/request` (website and app) answers 503 `errors.auth.otp_delivery_failed`. Phone-link requests keep the neutral 202 answer, so a delivery error does not reveal that the email and password were correct.
- Public docs: APITxT publishes developer docs with a Balance API, the sendOTP response and an OTP delivery webhook. A successful sendOTP answers `{"status":"success","message":"Sms OTP Sent Successfully","data":{"request_id":"SMS-OTP-A1B2C3D4","mobile":"919999999999","cost":0.25}}`. LUVZY keeps `data.request_id` (must match `^[A-Za-z0-9._:-]{1,100}$`) and `data.cost` (numeric, 0 to 1000) in `sms_send_logs`; anything else in the body is dropped, and a bare `{"status":"success"}` still counts as sent with empty fields. The provider's `mobile` field is never stored.
- SMS send log (`sms_send_logs`): one row per OTP SMS attempt (APITxT or Twilio), written by `SmsSendLogRecorder` right after the send. It holds the provider, purpose, request id, cost, a phone fingerprint (HMAC) and the last 4 digits, the send status and delivery fields. It never holds the OTP, the full number or the auth key. Recording is bookkeeping only: every error in it (for example a missing table) is swallowed, so sending, responses and challenge cleanup are unchanged. Demo mode sends nothing and writes no row. Rows older than 365 days are removed by `accounts-analytics:prune`. There is no SMS list or report API at APITxT, so the admin SMS counts, delivery rates and cost come from this table.
- Balance API: `POST {APITXT_BASE_URL}{APITXT_BALANCE_ENDPOINT}` (default `/api/balance`) with the key as the `authkey` form field, never in the URL. The docs also show an `authkey` header, but a live check on 2026-12-17 answered 400 "Authentication Key is required" for it; the query string works too but would put the key in URLs. Success: `{"status":"success","message":"OK","data":{"balance":1284.5,"currency":"INR"}}`. 401 is an invalid key, 403 a disabled key or a server IP that is not whitelisted, 500 a provider error. APITxT can also return errors with HTTP 200 and a `status` other than `success`; those are treated as errors. It is called once an hour by `accounts-analytics:sync apitxt` (5 s connect and 10 s total timeout) and on "Sync now" in the admin Accounts Analytics page.
- Delivery webhook: set `APITXT_WEBHOOK_TOKEN` to a random secret of at least 32 characters (letters, digits, `_`, `-`; for example `openssl rand -hex 32`), then enter this URL as the OTP delivery report URL in the APITxT dashboard: `https://<your-api-domain>/api/v1/sms/apitxt/delivery-reports/<APITXT_WEBHOOK_TOKEN>`. APITxT POSTs a form field `data` holding a JSON string, `[{"requestId":"SMS-OTP-...","report":[{"number","status","desc","failedReason","date"}]}]`, and expects HTTP 200. The route answers 404 while the token is unset or shorter than 32 characters, and 404 for a wrong token (compared with `hash_equals`); wrong-token attempts are limited to 30 a minute per IP (then 429). Limits: 256 KB body, 500 items, 20 reports per item (422 above). The webhook only updates delivery fields of existing `sent` rows matched by `request_id`; an unknown request id is ignored, a delivered or failed status is never downgraded to unknown, and a later terminal report replaces an earlier one only when its `date` (read as India time) is newer. APITxT documents no signature, so the secret path is the only credential: anyone holding the token could falsify delivery statuses, and the token appears in web server access logs. Rotate it in `.env` and in the APITxT dashboard if those logs leak. Response: `{"status":"ok","updated":n,"ignored":m}`.
- APITxT dashboard checklist: create a DLT-approved OTP template that uses the `{otp}` variable and note its template id (`APITXT_OTP_TEMPLATE_ID`); the SMS text should state the same validity as Laravel (codes expire after 5 minutes); register the approved sender id; keep SMS balance topped up; if APITxT restricts API access by IP, whitelist the production server IP.
