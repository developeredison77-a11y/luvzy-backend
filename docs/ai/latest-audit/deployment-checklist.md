# Production deployment checklist

Status: checklist only. Nothing here has been verified on staging or production. Verdict remains NOT READY.

Updated: 2026-11-29

## Application

- [ ] Set APP_ENV=production and APP_DEBUG=false.
- [ ] Run `php artisan key:generate` once and keep APP_PREVIOUS_KEYS for rotation.
- [ ] Set APP_URL=https://<real host> to the real host.
- [ ] Confirm the app forces the root URL and https scheme from APP_URL in production.

## Host and proxy trust (AUD-024)

- [ ] Set TRUSTED_HOSTS with extra hosts beyond the APP_URL host as a comma list.
- [ ] Set TRUSTED_PROXIES with load balancer IPs or CIDRs.
- [ ] Do not use `*`, `**`, `REMOTE_ADDR` or any `/0` range in TRUSTED_PROXIES; the app rejects them on purpose.
- [ ] Confirm only X-Forwarded-For, X-Forwarded-Proto and X-Forwarded-Port are trusted.
- [ ] Verify with a request using a forged Host header that it returns 400 or 404, not a page.
- [ ] Confirm admin password reset email links use APP_URL.
- [ ] Confirm rate limits key on the real client IP behind the load balancer.

## OTP

- [ ] Set LUVZY_DEMO_OTP to false or remove it in production.
- [ ] Confirm the demo OTP requires a local or testing environment and a loopback APP_URL host.
- [ ] Set OTP_PHONE_HOURLY_LIMIT (default 10 issued challenges per phone per hour).
- [ ] Set OTP_GLOBAL_HOURLY_LIMIT (default 0 = off; set a value only with an SMS cost model).
- [ ] Set TWILIO_ACCOUNT_SID, TWILIO_AUTH_TOKEN and TWILIO_FROM.

## Sessions and CORS

- [ ] Set SESSION_DRIVER=database or redis.
- [ ] Set SESSION_SECURE_COOKIE=true.
- [ ] Set SESSION_DOMAIN, SESSION_SAME_SITE and SESSION_ENCRYPT.
- [ ] Set SANCTUM_STATEFUL_DOMAINS and LUVZY_WEB_ORIGINS to real website origins only.
- [ ] Confirm localhost dev origins are not added in production and `*` is never allowed.

## Security headers

- [ ] Confirm global middleware sends X-Frame-Options DENY, CSP frame-ancestors 'none', nosniff and Referrer-Policy.
- [ ] Confirm HSTS is sent only on HTTPS requests.
- [ ] Verify with `curl -sI https://<host>/up`.
- [ ] Confirm TLS terminates before the app and the proxy sends X-Forwarded-Proto.

## Database

- [ ] Use MySQL 8 or 9 with InnoDB.
- [ ] Set the DB_* keys.
- [ ] Set MYSQL_ATTR_SSL_CA for TLS to the database.
- [ ] Run `php artisan migrate --force` BEFORE restarting web/PHP-FPM, queue workers and Reverb, then run `php artisan queue:restart` and restart Reverb. New code reads columns (for example `users.missed_call_streak`) that only the migration creates.
- [ ] Back up before every migration.
- [ ] 2026-12-19 release: the migrations `2026_12_19_000001` (`users.missed_call_streak_callers`) and `2026_12_19_000002` (`call_sessions.gift_count`, backfilled) must run before the new code serves calls; without `gift_count`, gift sends fail.
- [ ] 2026-12-19 release: `REGISTRATION_REQUIRES_DOB` defaults to true, so a website bundle or app build without the date of birth field gets a 422 at sign-up. Deploy the website together with or before the backend, and set `REGISTRATION_REQUIRES_DOB=false` until an app build with the date of birth field is in users' hands, if an older build is installed anywhere.
- [ ] Confirm the financial race suite was verified on local MySQL 9.7.1 only (AUD-018); staging MySQL verification remains open.

## Queue

- [ ] Set QUEUE_CONNECTION=database or redis.
- [ ] Confirm BanCallChannel uses tries 5 and timeout 30.
- [ ] Confirm SettleCallAtFundedHorizon uses tries 3 and timeout 30.
- [ ] Confirm DeliverNotificationCampaign (queue `push-bulk`) uses timeout 80, unique per run, insertOrIgnore inserts and the unique (campaign_run_id, user_id) delivery index (migration 2026_12_12_000005). It works in ~50 s slices and releases itself to continue, so a large audience never outlives retry_after.
- [ ] Confirm SendNotificationPush uses timeout 60 and claims rows atomically (`queued` to `sending`); `notifications:sweep-stale-pushes` (every 10 minutes) fails rows stuck queued or sending for over an hour.
- [ ] Keep DB_QUEUE_RETRY_AFTER or REDIS_QUEUE_RETRY_AFTER (default 90) above every job timeout; the notification jobs time out at 60-80 s.
- [ ] Run two supervised workers under systemd or supervisor. (1) Dedicated push worker: `php artisan queue:work --queue=push --timeout=30 --tries=1 --sleep=1` (incoming-call and cancel FCM pushes; a running bulk job must never delay a ring). (2) `php artisan queue:work --queue=default,push-bulk --timeout=80 --tries=5` (automatic notification pushes, then campaigns). Run `php artisan queue:restart` after deploy.
- [ ] Ring-device rule: `CALLS_REQUIRE_RING_DEVICE` defaults to true. With it on, a girl can go online only with a ring-capable Android phone, and online girls without one are set offline within 10 minutes (source `no_ring_device`). Rollback switch: set `CALLS_REQUIRE_RING_DEVICE=false`, then `php artisan config:cache`. Optional `CALLS_RING_DEVICE_FRESH_DAYS` (default 30).
- [ ] Incoming-call alerts are essential: they ignore the admin automatic-notification switches (master, type, audience, per-member override). Check the production switches before deploy; other automatic types still obey them. `call.cancel` is HIGH priority and `call.incoming` carries `ring_expires_at_ms`.
- [ ] `GET /calls/incoming` uses its own `calls-incoming` limiter (90/min per member) and no longer shares the 120/min `api` budget.
- [ ] Seed the notification templates: `php artisan db:seed --class=NotificationTemplateSeeder --force` (idempotent; never touches existing rows).
- [ ] Run `php artisan queue:restart` on every deploy.
- [ ] Monitor failed_jobs.

## Scheduler

- [ ] Run cron `* * * * * php /path/artisan schedule:run`.
- [ ] Confirm notifications:dispatch-campaigns runs every minute.
- [ ] Confirm calls:sweep runs every minute and ends stale or unfunded calls; it is critical for billing.
- [ ] Confirm sanctum:prune-expired runs with --hours=24.
- [ ] Confirm website-auth:prune-otp-challenges runs at 03:20.
- [ ] Confirm website:prune-expired-stories runs hourly and removes leftover luvzy-media-* temp files.
- [ ] Confirm notifications:prune runs with --days=15 at 03:40.
- [ ] Verify with `php artisan schedule:list`.
- [ ] Run `php artisan finance:wallet-reconcile` after deploy and periodically, and check the output.
- [ ] Run `php artisan media:strip-profile-images --dry-run`.

## Reverb

- [ ] Set BROADCAST_CONNECTION=reverb.
- [ ] Set REVERB_APP_ID, REVERB_APP_KEY and REVERB_APP_SECRET to random values.
- [ ] Set REVERB_HOST, REVERB_PORT and REVERB_SCHEME=https to the public values.
- [ ] Set REVERB_SERVER_HOST and REVERB_SERVER_PORT to the bind values.
- [ ] Set REVERB_ALLOWED_ORIGINS to real website hosts only.
- [ ] Set REVERB_APP_ACCEPT_CLIENT_EVENTS_FROM=none.
- [ ] Enable REVERB_APP_RATE_LIMITING_ENABLED=true.
- [ ] Run `php artisan reverb:start` supervised behind a TLS websocket proxy.
- [ ] Confirm the website build needs VITE_REVERB_APP_KEY, VITE_REVERB_HOST, VITE_REVERB_PORT and VITE_REVERB_SCHEME to match.
- [ ] Note: the Flutter app uses HTTP polling only, not websockets.

## Cache and mail

- [ ] Set CACHE_STORE to database or redis.
- [ ] Confirm rate limiters rely on the cache and it must be shared by all app servers.
- [ ] Set MAIL_MAILER to a real mailer.
- [ ] Set MAIL_FROM_ADDRESS and MAIL_FROM_NAME.
- [ ] Verify an admin password reset email arrives and its link uses APP_URL.

## Storage and media

- [ ] Set FILESYSTEM_DISK.
- [ ] Confirm the local private disk has serve=false and no public route.
- [ ] Set AWS_* keys if S3 is used.
- [ ] Set STORIES_FFPROBE_BINARY and STORIES_FFMPEG_BINARY to installed binaries.
- [ ] Run `php artisan storage:link` for the public disk.
- [ ] Allow 5 MB coin package images: PHP-FPM `upload_max_filesize` at least `6M` and `post_max_size` at least `8M`; nginx `client_max_body_size` at least `8m`.
- [ ] Back up the storage directory.
- [ ] Run `php artisan coin-packages:normalize-images --dry-run`, then without `--dry-run`, once after deploying image standardization: it makes existing coin package images transparent 640x480 (idempotent); originals are kept in `coin-packages/{id}/originals/`.

## Payments

Payment gateway and payout provider integration are out of scope for this audit.

- [ ] Set RAZORPAY_KEY_ID, RAZORPAY_KEY_SECRET, RAZORPAY_WEBHOOK_SECRET and RAZORPAY_BUSINESS_NAME.
- [ ] Keep COIN_PURCHASES_DUMMY_ENABLED false or absent in production.
- [ ] Optional: RAZORPAY_REFUND_UNCONFIRMED_FAIL_HOURS (default 24, minimum 1). A refund still CREATING/UNKNOWN with no Razorpay refund id after this many hours is marked failed by reconciliation and its coin hold is released (FIN-02, 2026-12-18).
- [ ] Keep the web server access logs private: the APITxT delivery-report token is part of the callback URL path (SEC-M-05).

## Admin bootstrap

- [ ] Set ADMIN_MAIL and ADMIN_PASSWORD with a minimum of 14 characters.
- [ ] Run `php artisan db:seed --class=AdminSeeder` or `php artisan admin:create`.
- [ ] Remove ADMIN_PASSWORD from env after the first seed.

## Logging and monitoring

- [ ] Set LOG_CHANNEL and LOG_LEVEL to warning or error in production.
- [ ] Check uptime on /up.
- [ ] Alert on failed jobs and on calls:sweep not running.

## Build and deploy

- [ ] Run `composer install --no-dev --optimize-autoloader`.
- [ ] Run `composer audit --locked --no-dev` and expect no advisories.
- [ ] Run the admin asset build with npm or pnpm.
- [ ] Run `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache` and `php artisan event:cache`.
- [ ] Run `php artisan migrate --force`.
- [ ] Run `php artisan db:seed --class=NotificationTemplateSeeder --force` once after this release: it adds the three referral reward notification templates (additive, keeps admin edits). Existing `pending_review` referral rewards are not notified.
- [ ] Before a release test run, forward-migrate the synthetic `luvzy_financial_test_<12hex>` database too; a stale schema silently stops the MySQL race suite (ENV-01, 2026-12-18).
- [ ] Run `php artisan queue:restart`.
- [ ] Restart Reverb.

## Owner-blocked open items

- [ ] Set AGORA_APP_ID and AGORA_APP_CERTIFICATE; set AGORA_CUSTOMER_ID and AGORA_CUSTOMER_SECRET (REST channel ban) and AGORA_NCS_SECRET (webhook signature). The last three are missing locally.
- [ ] Review AGORA_TOKEN_TTL_SECONDS, CALL_RING_TIMEOUT_SECONDS, CALL_HEARTBEAT_INTERVAL_SECONDS and CALL_HEARTBEAT_STALE_SECONDS.
- [ ] Complete Agora staging verification (see agora-staging-verification.md). While AGORA_PAID_ENFORCEMENT_VERIFIED is false, paid calls stay gated off.
- [ ] Keep AGORA_PAID_ENFORCEMENT_VERIFIED=false until the provider-side cut-off at the funded boundary is verified in an isolated Agora staging project.
- [ ] Confirm Android release keystore and final package ID (debug-signed now, AUD-014).
- [ ] Confirm iOS build.
- [ ] Android release: run `tool/build_android_release.sh` (default builds the Play AAB and split APKs, obfuscated; archive `build/symbols` privately, never ship it). It refuses non-https or local API hosts, Razorpay flags and unknown `.env` keys. The release build targets API 36 (MOB-01, 2026-12-18).
- [ ] Device check before the Play upload: incoming call, a GSM call arriving mid-call (READ_PHONE_STATE removed), Bluetooth audio, call summary Report/Block, Android 16 back navigation.
- [ ] Keep sideloaded split APKs and the Play build apart: split APK versionCodes are ABI-offset (+1000/+2000), so a sideloaded APK outranks the Play build of the same version.
- [ ] Confirm final legal text (AUD-009).
- [ ] Confirm signed-out account deletion path (AUD-010).
- [ ] Commit the missing `assets/video/welcome.mp4` to the Flutter repo (AUD-026).
- [ ] Run the disguised-PHP upload test on Linux CI (AUD-023).
