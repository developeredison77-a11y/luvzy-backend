# LUVZY post-staging incremental audit and pre-deployment verification (2026-12-24/25)

Final status: **BLOCKED — OWNER DECISION REQUIRED** (also needs external access for staging logs and the release build).

## 1. Baseline

| Repo | Staging deploy (2026-12-23, per deploy notes) | Audited `develop` (= origin/develop) | Commits after staging |
|---|---|---|---|
| backend | d63ef9e | df12f35 | f9420e5 short paid call refund, 714691c block ratings on refunded calls, b110385 story viewers, d009747 auto-offline after any 3 missed calls, df12f35 App Settings |
| app | 82e4c37 | 09bd622 | 9732b84 story viewers/icons, 06916f5 setup DOB field, 34e525b sign-up DOB prefill, 7901f97 phone hint fix, 4a15d2e full-screen welcome, 09bd622 app_status gates |
| website | df437ac | dd0ea10 | 2b70e44 + cb54d88 sign-up DOB, dd0ea10 maintenance page + Play banner |

- Staging evidence (public HTTP only, no server access): `/up` 200; `/api/v1/app-status` 404, so App Settings (df12f35) is not deployed. Whether d009747 was redeployed cannot be confirmed without server access.
- `main` unchanged (backend 89768da, app 74447b7, website f51626f). Play Billing still parked on local `feature/play-billing`.
- New migrations after staging: `2026_12_24_100000_create_app_settings_table`, `2026_12_24_100001_add_app_settings_admin_permissions` (both additive).
- Dev DB `luvzy_db` (read-only check): 2026_12_22 000001–000004 ran (batch 6); payout fingerprint backfill complete (1 account, 0 missing); only the parked Play Billing migrations 2026_12_23_000001/000002 are pending (correct).

## 2. Findings fixed in this audit (all independently re-tested; judge PASS)

| Sev | Repo | Finding | Fix | New/pre-existing |
|---|---|---|---|---|
| HIGH | backend | Website-only maintenance broke every app image: app media URLs are `/api/v1/home/...` (website surface) | `EnforceClientAccess` picks the surface by credential: Sanctum personal access token = app, cookie session/guest = website, `/api/mobile/v1` = app | New (df12f35) |
| MEDIUM | backend | An app token on `/api/v1` skipped Android maintenance and the version gate | Same fix | New (df12f35) |
| MEDIUM | backend | Website calling disabled only in the website UI; a website session could start/accept a call and get Agora credentials | `RequireAppClientForCalls` (`calls.app-only`) on calls store/accept/token → 403 `calls_app_only`; `/calls/config` reports calling off for sessions | Pre-existing |
| MEDIUM | backend | Real-MySQL `FinancialMySqlRazorpayContentionTest` failed: gate read `app_settings` before exemptions; table missing → 500 before the wallet lock | Exempt paths decided before the settings read; only the settings read fails open (reported). Isolated synthetic DB migrated (additive) | New (df12f35) |
| MEDIUM | backend | Public `/app-status` created a session row per call and sent cookies on a cacheable response | App-status routes stateless | New (df12f35) |
| MEDIUM | backend | `/app-status` 120/min per IP risky behind carrier NAT | 600/min, own bucket | New (df12f35) |
| LOW | backend | A website session cookie on `/api/mobile/v1` counted as the app | Mobile API group is bearer-only (stateful middleware removed) | New (df12f35) |
| LOW | backend | A gate blocked the app's payment confirmation (coins still arrived via webhook/reconcile) | `api.wallet.orders.verify` open for signed-in members under gates (verification logic untouched) | New (df12f35) |
| LOW | backend | Short-call fraud alert window duplicated the refund window setting; keys undocumented | Defaults to `CALL_GRACE_SECONDS`; `.env.example` documents `FRAUD_*` | New (f9420e5) |
| LOW | backend | Age filter used the UTC date, registration uses IST; with the DOB prefill, sign-ups 00:00–05:30 IST were hidden | `whereAgeAllowed` uses the IST cutoff | Pre-existing, made common by 34e525b |
| LOW | app | Play URL check used `android.net.Uri` (CVE-2017-13274 on unpatched devices) | `java.net.URI`, strict rules, link rebuilt from the validated package id; Kotlin unit test | New (09bd622) |
| LOW | app | Migration and forced-update screens had no sign-out | Shared `LogoutAction` | New (09bd622) |
| LOW | app | Earnings showed "Payout account verified" next to "No payout account yet" (seen on staging) | Unlabelled failing checks; now titled "Still needed to withdraw" | Pre-existing |

## 3. Verification evidence

- Backend full suite (SQLite): 3637 tests, 1 failure = known Windows `finfo` case (`QaStoriesVisibilityTest` "php as jpg"); needs a Linux/CI run.
- Real MySQL (isolated `luvzy_financial_test_*`): 117/117 after the additive migration.
- After the final inline edits: AppSettings + MobileApi + CallAppOnly 53 OK; all 34 test files touching `/api/mobile/v1` OK; judge re-ran 328 targeted tests OK.
- pint clean on changed files; admin `tsc` clean; `composer audit` clean; npm/pnpm audit 1 moderate (axios < 1.22.0, backend admin and website via `agora-rtc-sdk-ng`).
- App: `flutter analyze` clean; 2984 tests (one timing flake in `home_background_reload_test`, green on re-run); Kotlin unit tests pass; debug APK builds. `dart format` would change 8 files (style only, not applied).
- Website: 700 tests, `tsc -b` clean, eslint 0 errors, production build OK (773 kB main chunk).
- Staging device (Samsung M05, staging debug build 09bd622): cold start, host tabs, profile, settings, earnings, withdrawal list, 40 s background/resume all pass; app fails open when `/app-status` is missing; notification and full-screen intent permissions granted.
- Second opinion (OpenCode, different model family): BLOCKED 4 times (models timed out/unavailable).

## 4. Open findings not fixed (need owner decision or are backlog)

| Sev | Area | Item | Why not fixed |
|---|---|---|---|
| CRITICAL (Play) | backend/clients | Account deletion only suspends the account; Play requires deletion of account data | Data erasure + retention period need an owner decision |
| CRITICAL (product) | app | Play build cannot buy coins: calls, gifts, chat packs, Spotlight, referral qualification unusable for app-only members | Payment owner decision (Play Billing parked) |
| HIGH (Play) | clients | Sign-up DOB pre-filled to exactly 18 years ago; weak age screening for a dating app | Owner asked for the prefill on 2026-12-24 |
| HIGH (Play) | legal | 29 placeholders in privacy/terms/guidelines; no public contact; CSAM contact/process missing | Owner data |
| HIGH (ops) | Firebase | New package `in.luvzy.app` not registered; background incoming calls won't ring | Owner Console action |
| MEDIUM | safety | No child-safety/underage report category | New feature in 3 repos; owner approval |
| LOW | calls | Stale-heartbeat end can still refund minute 1 after longer real talk (≤3/caller/day) | Changes the approved refund rule |
| LOW | calls | One caller ringing 3 times can force a host offline | Owner rule "any 3 missed calls" (2026-12-24) |
| LOW | calls | Lock-screen call can open wallet/gifts without unlocking | Backlog |
| LOW | perf | `call_sessions.created_at` index for the fraud query | Backlog (additive migration) |
| LOW | deps | axios bump; remove unused `agora-rtc-sdk-ng` from the website | Dependency change; approval |
| INFO | tests | `CallFixtures` acts as the app by default; website-session tests must opt out | Accepted risk |

## 5. Scores (0–10)

Security 8.5 · Code quality 7 · Architecture 7 · Functional completeness 7 · Financial integrity 8.5 · Performance/scalability 6.5 · Tests/reliability 8 · Play Store compliance 4.5 · Production readiness 4.

## 6. Deployment notes (not executed)

Staging redeploy of these commits: `php artisan migrate --force` (2 additive App Settings migrations), `php artisan db:seed --class=NotificationTemplateSeeder --force`, `config:cache`, `route:cache`, `queue:restart`, rebuild website. The `app_settings` migration must run with or before this code; otherwise the gate fails open (reported) and maintenance/version controls do nothing. Production: nothing is served yet; the first deploy migrates a fresh DB. Server settings to confirm: `SESSION_SECURE_COOKIE=true`, `TRUSTED_PROXIES` if a proxy/CDN is used, APITxT webhook path excluded from access logs.
