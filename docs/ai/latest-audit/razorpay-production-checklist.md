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
- [ ] Migrations applied in this order: `2026_11_30_000003`, `2026_11_30_000004`, `2026_12_01_000001`, `2026_12_01_000002`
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
- [ ] Android: Play Billing Library 5.2 or later with user choice billing integrated
- [ ] Android: `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED=true` set only after enrolment
- [ ] Android: external transaction reporter built and tested (not present today)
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
