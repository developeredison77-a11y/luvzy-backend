# Launch baseline — 2026-12-23

Recorded at the start of the "Final Security Audit, Staging Verification, Production Deployment and Live Launch" task. No secrets in this file.

## Production baseline (`main` = `origin/main`)

| Repo | Commit | Subject |
|---|---|---|
| luvzy-backend | `89768da` | feat: owner decisions, host terms lock, referrals and reviewer login |
| luvzy-app | `74447b7` | feat: host terms gate, DOB sign-up, earnings and call safety updates |
| luvzy-website | `f51626f` | feat: host terms, DOB registration, delete account and legal pages |

`backup-2` exists locally and on every remote. It is never deleted or overwritten.

## Uncommitted work at task start

All uncommitted work in the shared trees was preserved without touching the working tree:

- Local branch `snapshot/2026-12-23-uncommitted` (never pushed): backend `feb44b1` (105 files), app `24376be` (75 files), website `c228a29` (6 files). Excluded: `.env`, `.env.local`, `.env.production`, `.env.development.local`, `google-services.json`, `key.properties`.
- Local branch `feature/play-billing` (backend, app; never pushed, not deployed) points at the snapshot. It holds the parked Google Play Billing Phase 2 work (owner decision 2026-12-23: park it).

## Release candidate (`develop`)

`develop` is cut from `main` and contains the snapshot minus Google Play Billing:

- every referral reward requires admin approval before the 500 coins are credited (member inbox + push for pending, added and not approved; Terms Referral Policy updated, dated 23 December 2026);
- story viewer actions in a right-side rail (app);
- continuous boot loader dot wave (app);
- `security:check-deployment` covers more production settings; `league/commonmark` 2.10.14 -> 2.11.1 (advisory PKSA-pfdn-kcbw-n4m7);
- Google Play rejection simulation audit document.

No migrations. Deploy steps beyond code: `php artisan db:seed --class=NotificationTemplateSeeder --force`, then `php artisan queue:restart`.

## Payments

Payment verification: **BLOCKED — OWNER RESERVED PAYMENT VERIFICATION**. Razorpay stays in Test Mode. No payment code, product, migration or business-rule changes are part of this task.
