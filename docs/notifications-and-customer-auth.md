# Customer accounts and in-app notifications

## Scope

The website and Flutter app use Laravel for phone OTP sign-in and registration, in-app notification inbox reads, read state, and opt-in preferences. A new phone number must pass OTP verification before the registration form opens. After successful verification, the API issues a short-lived registration token containing ten digits followed by sixteen alphanumeric characters; the database stores only its keyed hash and registration accepts it once. Other prototype activity (profiles, chats, calls, wallet, stories, and payments) remains local/demo data.

## First-time setup

1. Set the web frontend's exact origins in `LUVZY_WEB_ORIGINS` as a comma-separated allowlist, for example `http://localhost:5173`. Do not use a wildcard with credentialed requests.
2. Add the same frontend hosts (including ports) to `SANCTUM_STATEFUL_DOMAINS`, for example `localhost:5173,127.0.0.1:5173`.
3. For local browser development, open both the website and API using the same hostname (`localhost` for both, or `127.0.0.1` for both). For production, use HTTPS and configure the session cookie domain, secure-cookie flag, and `APP_URL` for the deployment's domains.
4. Apply schema migrations using the deployment's normal migration process. These include phone OTP challenges and verified registration proof, a nullable customer email for phone-only accounts, profile text locations and notification/campaign tables. The Cities catalog and its dedicated API/admin module have been removed.
6. Run the Laravel scheduler every minute and a queue worker. The database queue is the project's existing default:

```sh
* * * * * cd /path/to/luvzy-backend && php artisan schedule:run >> /dev/null 2>&1
php artisan queue:work --tries=5 --timeout=120
```

The scheduler creates due campaign runs; the worker writes inbox rows. Both steps are required for immediate and scheduled campaigns. The unique campaign-run and recipient constraints prevent duplicate records on retries.

The same scheduler also runs `notifications:prune --days=15` every day at 03:40 (server time), deleting member notifications older than 15 days. Check it on the server with `php artisan schedule:list`; run it by hand with `php artisan notifications:prune`.

## Client configuration

- Website: set `VITE_API_BASE_URL` to the Laravel origin when it is not available on the current hostname at port 8002. The browser uses Sanctum's CSRF cookie and credentialed session requests; it stores no bearer token.
- Flutter: pass `--dart-define=LUVZY_API_BASE_URL=https://api.example.com`. Android debug builds default to the emulator host `http://10.0.2.2:8002`; release builds do not enable Android cleartext traffic. iOS and physical devices need a reachable HTTPS origin (or a local HTTPS tunnel).

## Endpoints

- Website OTP: `POST /api/v1/website/auth/otp/request`, `POST /api/v1/website/auth/otp/verify`, `POST /api/v1/website/auth/register`.
- App OTP: `POST /api/v1/app/auth/otp/request`, `POST /api/v1/app/auth/otp/verify`, `POST /api/v1/app/auth/register`.
- Legacy compatibility: `POST /api/v1/auth/register`, `POST /api/v1/auth/login`, `GET /api/v1/auth/me`, `POST /api/v1/auth/logout`.
- `GET /api/v1/notifications` (20 per page and unread metadata)
- `PATCH /api/v1/notifications/{id}/read`, `PATCH /api/v1/notifications/read-all`
- `PATCH /api/v1/notification-preferences`
- Admin routes for recipient search/count, campaign create, and cancellation are registered under `/admin/notification-campaigns/*`; all require `notifications.templates.manage`.

Phone registration requires a verified phone, a valid one-time registration token, name, free-text `city`, account type (`boy`/`girl`) and explicit adult consent. Email, date of birth and password are not collected. In-app notification consent is optional and defaults off. Campaign recipients must be active and opted in at delivery time. Audiences can be all eligible users, one profile type (`boy`/`girl`), or one searched eligible account. Delivery modes are immediate, once, daily until cancelled, or daily over an inclusive UTC date range. Campaign message copy is snapshotted from its selected template. Existing website and Flutter clients that still depend on a city-options endpoint or `city_id` must be updated before using registration against this API.

## Operational limits

Production OTP delivery requires the configured SMS provider. The app's API URL, web CORS/stateful domains, scheduler, queue worker, and deployed database still require environment-specific setup. Do not run production migrations from this development task.
