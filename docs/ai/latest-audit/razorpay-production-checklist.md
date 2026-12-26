# Razorpay production checklist (unchecked)

Status: **NOT READY.** Nothing here is checked. Each box needs evidence from the production host and, where stated,
the owner's written approval. Do not mark a box from an assumption.

Operator steps (Dashboard, Live Mode switch, env values) are in [../../razorpay-integration.md](../../razorpay-integration.md).
This file is the gate list. Placeholders such as `<YOUR_...>` must be replaced only in the host's secret store.

## 1. Owner approvals

- [ ] Owner written approval for live payments
- [ ] Owner decision on SEC-02 (admin MFA and step-up re-auth for finance roles)
- [ ] Owner decision on refund policy (eligibility, amounts)
- [ ] Owner decision on iOS Razorpay (Apple digital goods rules)
- [ ] Owner decision on Google Play User Choice Billing enrolment and tax split
- [ ] Owner approval for each commit, push and deploy in backend, website and app repos

## 2. Razorpay account

- [ ] KYC complete in Razorpay Dashboard
- [ ] Website and domain approved by Razorpay
- [ ] Live API keys created (`rzp_live_`), separate from test keys
- [ ] Test keys revoked or removed from the server
- [ ] Manual capture chosen in Dashboard (recommended, see section 9), or an explicit decision to keep auto-capture

## 3. Server environment

- [ ] `APP_ENV=production`
- [ ] `APP_DEBUG=false`
- [ ] `APP_URL` uses `https://`
- [ ] `RAZORPAY_MODE=live`
- [ ] `RAZORPAY_KEY_ID` starts with `rzp_live_`; `RAZORPAY_KEY_SECRET` set from the host secret store
- [ ] `RAZORPAY_WEBHOOK_SECRET` is the live webhook secret, different from the key secret and from test
- [ ] `RAZORPAY_ALLOW_TEST_IN_PRODUCTION` unset
- [ ] `RAZORPAY_ENABLED` set to `true` only after the first verified live purchase is approved
- [ ] `RAZORPAY_WEBSITE_ENABLED` set as the owner approved
- [ ] `RAZORPAY_ANDROID_ENABLED` and `RAZORPAY_IOS_ENABLED` both `false` unless section 10 is complete
- [ ] `COIN_PURCHASES_DUMMY_ENABLED` `false` or unset
- [ ] `RAZORPAY_WEBHOOK_MAX_BYTES` left at `262144` or lower
- [ ] `php artisan config:cache` run after the final `.env` change

## 4. Sessions and cookies

- [ ] `SESSION_SECURE_COOKIE=true` (the code defaults to this only when `APP_ENV=production`; set it explicitly)
- [ ] `SESSION_ENCRYPT=true` (per `.env.example` production note)
- [ ] Session cookies are sent only over HTTPS

## 5. HTTPS and TLS

- [ ] Valid certificate on the public host, with auto-renewal
- [ ] HTTP redirects to HTTPS
- [ ] TLS 1.2 or later only; weak ciphers disabled
- [ ] HSTS considered and decided by the owner

## 6. Reverse proxy and webhook body limit

- [ ] `TRUSTED_PROXIES` set to the exact load balancer or proxy IP or CIDR. Never `*`. (`SEC-03`)
- [ ] nginx `client_max_body_size 256k;` on the webhook location (`/api/v1/payments/razorpay/webhook`)
- [ ] Proxy does not rewrite the request body (signature depends on raw bytes)
- [ ] Proxy passes `X-Razorpay-Signature` and `X-Razorpay-Event-Id` headers unchanged

## 7. Database

- [ ] Application DB user has least privilege (no `GRANT`, no `DROP`, no schema changes at runtime)
- [ ] Migrations run by a separate deployment user, not the app user
- [ ] Migrations applied in this order: `2026_11_30_000003`, `2026_11_30_000004`, `2026_12_01_000001`, `2026_12_01_000002`, then the final-round migrations `2026_12_02_000001` to `2026_12_02_000005`, `2026_12_03_000001`, `2026_12_04_000001` (section 20)
- [ ] Production MySQL isolation level checked against the MySQL concurrency record (`razorpay-financial-concurrency.md`)
- [ ] MySQL version recorded

## 8. Secret storage

- [ ] Secrets only in the host secret store or the server `.env` with restricted file permissions
- [ ] `.env` not in git, not in build output, not in logs
- [ ] Key rotation procedure known (operator guide section 8)
- [ ] `APP_KEY` backup stored separately, with `APP_PREVIOUS_KEYS` procedure known

## 9. Dashboard: capture and webhook

- [ ] Capture mode decided: manual capture recommended, because an authorized payment on an expired order stays held until
      Razorpay's own window ends (N-05 residual)
- [ ] Live webhook entry created in Live Mode with its own secret
- [ ] Webhook URL: `https://<PRODUCTION_HOST>/api/v1/payments/razorpay/webhook`
- [ ] Events enabled: `payment.authorized`, `payment.captured`, `payment.failed`, `order.paid`, `refund.created`,
      `refund.processed`, `refund.failed`, `payment.dispute.created`, `payment.dispute.won`, `payment.dispute.lost`,
      `payment.dispute.closed`, `payment.dispute.under_review`, `payment.dispute.action_required`
- [ ] Alert email is a monitored mailbox
- [ ] A Dashboard test delivery returns 2xx

## 10. Queue and scheduler

Queue worker (run under a supervisor such as Supervisor or systemd, restart on failure):

```bash
php artisan queue:work --tries=12
```

- [ ] Worker runs under a supervisor and restarts on failure
- [ ] `QUEUE_CONNECTION` matches the worker (`database` or `redis`)
- [ ] `DB_QUEUE_RETRY_AFTER` longer than the longest job (webhook job timeout is 60 s; default 90 is enough)

Scheduler (one cron entry for the Laravel scheduler, path replaced on the host):

```cron
* * * * * cd /path/to/luvzy-backend && php artisan schedule:run >> /dev/null 2>&1
```

Payments commands the scheduler runs (from `routes/console.php`):

| Command | Schedule | Purpose |
|---|---|---|
| `payments:reconcile-razorpay` | every five minutes, `withoutOverlapping(15)`, `onOneServer` | Settle pending orders and refunds, expire stale orders, re-queue stuck events. Default `--limit=50`, `--budget=240`. |
| `payments:audit-consistency` | daily at 02:40, `withoutOverlapping`, `onOneServer` | Read-only ledger and payment consistency check. Non-zero exit on discrepancy. |
| `payments:detect-anomalies` | hourly, `withoutOverlapping`, `onOneServer` | Per-member monitoring alerts. Nothing is blocked. |
| `payments:sweep-razorpay-refunds-disputes` | daily at 03:10, `withoutOverlapping(30)`, `onOneServer` | Applies Dashboard refunds and disputes whose webhook was lost (window `RAZORPAY_REFUND_SWEEP_DAYS`). |

Not scheduled:

- [ ] `payments:report-play-external-transactions` is **not scheduled and not implemented**. It prints a warning and exits
      with failure. Do not schedule it until the reporter is built and tested.

Scheduler checks:

- [ ] Each command ran once on the host by hand and exited as expected
- [ ] Scheduler log shows the entries running

## 11. Monitoring and alerting

- [ ] Admin webhook monitor (`/admin/payments/webhooks`) reviewed daily: `failed` events, `pending` events older than 5 min,
      and `mode_mismatch` events
- [ ] Alert on queue worker down
- [ ] Alert on `pending` webhook count rising
- [ ] Alert on `captured_after_expiry` alerts (pinned section on the monitor)
- [ ] `storage/logs/payments-YYYY-MM-DD.log` (channel `payments`, warning level, kept 30 days) monitored or shipped
- [ ] Log rotation and disk space checked for `storage/logs`

## 12. Reconciliation runbook

- [ ] Operators know the monitor states (operator guide section 7.2)
- [ ] Operators know the common errors (operator guide section 7.3)
- [ ] Operators know to run `php artisan payments:reconcile-razorpay --limit=50` by hand after an outage
- [ ] Operators know that replay cannot double-credit or double-claw-back
- [ ] Operators know refunds without webhooks are settled by reconciliation
- [ ] Runbook owner named

## 13. Backups

- [ ] Database backups scheduled and tested with a restore
- [ ] Backup retention set by the owner
- [ ] Backups encrypted at rest; access restricted
- [ ] Restore test includes the payment tables and ledger

## 14. Dependencies

- [ ] `composer audit` clean on the release commit
- [ ] `pnpm audit --prod` clean for website and backend
- [ ] Razorpay SDK (`razorpay/razorpay`) version recorded and reviewed
- [ ] Last audit results dated in the release record

## 15. Firewall and network

- [ ] Only 443 (and 80 for redirect) open publicly; SSH restricted to admin IPs
- [ ] Database port not reachable from the internet
- [ ] Queue and admin ports not reachable from the internet
- [ ] Outbound access to `api.razorpay.com` allowed

## 16. Admin protection

- [ ] Admin login protected by MFA (`SEC-02`), or the owner accepts the risk in writing
- [ ] Step-up re-authentication for finance roles (refund, wallet adjust, reconcile)
- [ ] Admin accounts list reviewed; unused accounts removed
- [ ] Admin access logged

## 17. Mobile and store gates

- [ ] Android: Google Play User Choice Billing enrolment confirmed in Play Console
- [ ] Android: Play Billing Library 5.2 or later with user choice billing integrated (build uses 8.3.0; user choice not yet verified on a device, 2026-12-23)
- [ ] Android: `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED=true` set only after enrolment
- [ ] Android: external transaction reporter built (2026-12-23, uncommitted); tested against Play only with fakes; not verified in Play Console. See `docs/google-play-billing.md`
- [ ] Android: `--dart-define=LUVZY_RAZORPAY_CHECKOUT=true` only in a build the owner approves
- [ ] iOS: Apple policy decision recorded; iOS switch off unless approved
- [ ] Store listing and release notes do not claim Android or iOS Razorpay purchases are approved

## 18. Go-live test

- [ ] One real small purchase approved by the owner, on Live Mode, credited once
- [ ] One Test Mode end-to-end refund completed (refund, `refund.processed`, clawback) on the release build
- [ ] Real Razorpay webhook delivery verified (`razorpay-test-mode-verification.md`, section 4)
- [ ] `payments:audit-consistency` reports 0 discrepancies after the go-live purchase

## 19. Known residual risks (accepted only by owner)

- [ ] `SEC-02` admin MFA accepted or implemented
- [ ] `SEC-03` `TRUSTED_PROXIES` set or accepted
- [ ] `SEC-04` `X-Client-Platform` client-declared; platforms kept off, or bound to token first
- [ ] N-05 Razorpay-side authorization hold on expired orders accepted or mitigated by manual capture
- [ ] Synthetic-database concurrency results accepted as evidence, or production-like MySQL test run

## 20. Final hardening round additions (2026-12-01)

Nothing below is checked. Each box needs evidence from the production host, or the owner's written approval where stated.

### 20.1 Admin MFA rollout (SEC-02)

- [ ] Owner approves the MFA rollout in writing. The code is FIXED AND VERIFIED, but the rollout date and the decision to accept residual risk are the owner's.
- [ ] `ADMIN_MFA_ENFORCED` is unset or `true` in production. A `false` value is ignored outside `local` and `testing`, but do not set it anywhere else, so the config matches what happens.
- [ ] `ADMIN_MFA_ISSUER` set to the name shown in authenticator apps.
- [ ] Every administrator is told: at the next sign in they scan the QR code (or type the key), enter the first 6-digit code, and save the 10 recovery codes shown once.
- [ ] Each administrator has 10 unused recovery codes under Security (check the count only). The stored values are hashes; never copy or print them.
- [ ] Unlock runbook tested on staging: `php artisan admin:mfa-unlock <EMAIL>` lifts an attempt lock without a reset. It is audited as `admin.mfa.unlocked`.
- [ ] Reset runbook tested on staging, both paths: the panel reset (needs `admins.mfa.reset`, a recent MFA check and a written reason) and `php artisan admin:mfa-reset <EMAIL>` for break-glass.
- [ ] Before any reset, the person is identified out of band, and they enrol at once. A reset is trust on first use (`docs/admin-mfa.md`).
- [ ] Log alerting points at three lines: `Admin MFA lockout` (warning), `Admin MFA reset` (warning) and `Admin MFA enrolment completed` (notice). There is no email channel for these.
- [ ] `APP_KEY` rotation plan includes "every administrator regenerates recovery codes the same day" (`docs/admin-mfa.md`).

### 20.2 Deployment security check

- [ ] `php artisan security:check-deployment` runs on the production host after every deploy and exits 0.
- [ ] `php artisan security:check-deployment --assume-production` runs on staging before go-live. Its output shows setting names only; no secret value is printed.

### 20.3 Trusted proxies (SEC-03)

Set `TRUSTED_PROXIES` to the exact value for the hosting option. The table is in `docs/razorpay-integration.md` section 12.1.

- [ ] nginx and php-fpm on one host, nginx is the public edge: leave `TRUSTED_PROXIES` empty.
- [ ] nginx in front of a separate app server or container: `TRUSTED_PROXIES=127.0.0.1` (or the nginx container address). nginx sets `X-Forwarded-For $remote_addr` (overwrite, not append).
- [ ] Load balancer with fixed addresses: `TRUSTED_PROXIES=<LB_IP_OR_CIDR>` with the exact addresses the app sees as `REMOTE_ADDR`. The load balancer overwrites `X-Forwarded-For`, and the firewall blocks direct access to the app.
- [ ] Cloudflare or another CDN: list the CDN's published IPv4 and IPv6 ranges explicitly, refresh them when the provider changes them, and block direct-to-origin traffic.
- [ ] Dynamic edge IPs only: `TRUSTED_PROXIES_ALLOW_ALL=true` as a last resort, and only if the app is unreachable except through that edge.
- [ ] Never `*`, `**`, `REMOTE_ADDR` or a `/0` range. The app ignores them and logs a critical entry in production.
- [ ] Verified through the real edge: a request with a forged `X-Forwarded-For` does not reset the payment limiter. Until this box is checked, SEC-03 stays open.

### 20.4 Fraud controls (`RAZORPAY_FRAUD_*`)

- [ ] Owner reviews the thresholds under `services.razorpay.fraud` in `config/services.php` before go-live. Any `RAZORPAY_FRAUD_*` override is set on purpose and recorded.
- [ ] Order pauses: `signature_failures` (ON, threshold 5, cooldown 60 min) and `order_burst` (ON, threshold 15, cooldown 30 min) are reviewed as they stand.
- [ ] `failed_payments` stays OFF unless the owner signs off on `RAZORPAY_FRAUD_FAILED_PAYMENTS_ENABLED=true`.
- [ ] Alerts (recharge frequency, spend after a large credit, refunds and disputes in 90 days, admin adjustments) are reviewed daily on the payments monitoring pages.
- [ ] A named owner for the review workflow: acknowledge and resolve alerts, lift restrictions, acknowledge, resolve and repair discrepancies. Every action needs recent MFA and writes an audit entry.
- [ ] Repair is used only for the two classes it covers. A wallet balance mismatch is investigated and resolved with a note, never auto-repaired.

### 20.5 Razorpay Dashboard webhook

- [ ] The webhook secret is set in the Dashboard webhook entry. Observed failure: an entry saved with "Secret: Not provided" sent UNSIGNED deliveries. They were rejected with `400` and not stored, as designed. Fix the entry, then run `php artisan payments:reconcile-razorpay` to recover credits (`docs/razorpay-integration.md` section 8.1).
- [ ] The Dashboard secret equals `RAZORPAY_WEBHOOK_SECRET` on the server. Never print either value.
- [ ] Live Mode has its own webhook entry and secret, separate from Test Mode.
- [ ] A Dashboard test delivery returns 2xx, and the delivery log shows it.
- [ ] The Test Mode zrok webhook entry is deleted or disabled after testing. The zrok share is stopped and the isolated webhook gateway on port 8020 is no longer running.

### 20.6 How the other boxes change

- Section 1, SEC-02 owner decision: open until 20.1 is accepted in writing.
- Section 16, "Admin login protected by MFA (SEC-02)": code side done. Tick only after 20.1.
- Section 16, step-up for finance roles: done in code (`admin.mfa.recent`). Tick after 20.1 on staging.
- Section 18, "Real Razorpay webhook delivery verified": Test Mode PASS (REAL), see `razorpay-test-mode-verification.md` section 7. Live Mode still needs its own delivery check after go-live approval.
- Section 19, SEC-03: stays unchecked until 20.3 is verified through the real edge.
- Section 19, SEC-04: accepted only while mobile Razorpay is disabled. Mobile enablement needs device attestation first.
