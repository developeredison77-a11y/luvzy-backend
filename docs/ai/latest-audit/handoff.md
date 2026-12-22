> **Latest: owner decisions 2026-12-22, see `owner-decisions-2026-12-22.md`** (nine items: `luvzy_db` migrated and fingerprints backfilled, host terms re-acceptance gaps closed, margin guard default commission, alert thresholds, Play reviewer login prepared and disabled, `lang/en/legal.php` removed; docs only for F1-b hold, Play Billing / ₹500 referral threshold and the Play listing). Nothing committed.
>
> **Previous: release-blocker completion 2026-12-22, see `release-blockers-2026-12-22.md`** (hero text, referral earnings holds, combined fraud protections, legal documents, Play checklist; report sections A to E). The 4 migrations have since run on `luvzy_db`. Nothing committed.
>
> **Previous: incremental re-audit 2026-12-22, see `reaudit-2026-12-22.md`.** Verdict still NOT READY (payment verification owner reserved, legal docs draft, Play Console declarations pending). No critical or high findings; 6 low/medium fixes with reviewer PASS. Nothing committed.

# READ FIRST — production readiness, security and Google Play round, 2026-12-17/18

- **Verdict:** NOT READY. Play: NOT READY FOR SUBMISSION. The full §22 report, with scores, counts and Play verdicts, is the top section of `production-audit-final.md`.
- **Records:**
  - `issues.md`: issue register, plus a remediation log with every check result;
  - `google-play-compliance.md`: policy matrix with sources;
  - `API-security-matrix.md`: all 414 routes;
  - `owner-decisions.md`: OWNER APPROVAL REQUIRED.
- **Git state:** NOTHING IS COMMITTED. Baseline: backend `17c9502`, website `9ef51ac`, app `2f71d38`, all on `main`. Push = production deploy; the owner approves every commit and push.
  - Do not commit `luvzy-app/test/modules/discovery/matches_page_test.dart` (line endings only) or `android/app/google-services.json`.
- **Uncommitted changes, backend:**
  - Composer patch/minor updates (0 advisories);
  - admin step-up on template writes, notification images, story settings and user plan changes; automatic templates need `notifications.automatic.manage`; 5 more audit scopes;
  - stuck Razorpay refund holds auto-fail after `RAZORPAY_REFUND_UNCONFIRMED_FAIL_HOURS` (default 24);
  - Razorpay analytics header total fix;
  - chat pack coin-value snapshot, and chat gross aggregated in SQL;
  - 19 new MySQL race tests, 2 new SQLite test files (16 tests) and added cases in 7 existing files.
- **Uncommitted changes, website:** CSP without Agora origins; `camera=()` and `microphone=()`; ESLint `ignoreRestSiblings`.
- **Uncommitted changes, app:**
  - Android: targetSdk 36; Agora mediaProjection and `READ_PHONE_STATE` removed; `BLUETOOTH` maxSdk 30; `NFC` and Razorpay `DeeplinkActivity` removed in release; checkout pinned to 1.6.41; Razorpay flags forced off in release; `main()` refuses non-https or local API hosts; native logs debug-only.
  - Release script hardening (AAB plus APKs, obfuscation, 9-key `.env` allowlist).
  - Report/Block on the call summary and call history details.
- **Verification:** independent security, code and app reviews, then a final judge: **PASS**. Backend full 2929 tests (only the known AUD-023 failure); MySQL races 83/83; website 614/614; Flutter 2454/0 failed; release AAB/APK built with a throwaway key; 16 KB alignment 15/15.
- **Decisions in this round:**
  - SEC-M-03 fix reverted, kept as an accepted risk (the fix would drop call pushes);
  - ENV-01: the synthetic financial DB was forward-migrated (only that DB; `luvzy_db` untouched);
  - TEST-01: stale test expectation corrected.
- **Owner next steps:**
  1. Approve commit and push.
  2. Run the production deploy steps: `migrate --force` (no new migration this round), `config:cache`, `queue:restart`, admin build.
  3. Decide A1–A5 and the business-rule table in `owner-decisions.md`.
  4. Give VPS access, Agora staging, release keystore and package ID, final legal text, and a device session (checklist in `deployment-checklist.md`, "Owner-blocked open items").
- **Open low follow-ups:**
  - F2: a plan change inside `UserProfileUpdateService` skips the step-up;
  - SEC-A-03 admin CSP nonce;
  - SEC-A-06 prune of unattached notification images;
  - SEC-M-04 `actor_id`;
  - WEB-04/05 deployment config;
  - WEB-06;
  - an auto-failed refund writes only a log warning, no admin audit row;
  - call history is not refreshed after Block;
  - one unidentified Flutter flake under load.

# READ FIRST — Razorpay final hardening round, 2026-12-01 (docs only)

## 2026-12-01 current macOS state

CR-1–CR-5 financial fixes/regressions are pushed as backend `3d73c8f`; the webhook-only gateway and guide as `2ecd668`. Manual isolated-MySQL CI workflow `8b01efa` ran successfully as [GitHub Actions run 46713432085](https://github.com/developeredison77-a11y/luvzy-backend/actions/runs/46713432085): migrations through `2026_12_04_000001`, then **60 financial tests / 1,336 assertions**, zero skips/failures/errors. This is independent runner evidence for committed Codex changes. The lead-run combined tree, including owner-confirmed concurrent Claude API edits, separately passed backend SQLite **1,532/25,508** and isolated MySQL **60/1,336**. Website test correction is pushed as `luvzy-website` `6def081`; standard parallel suite **465/465**, build and lint pass. Independent correctness/security source reviews found no new high/critical defect. The prior judge found no code defect and requested independent MySQL execution; the CI run now satisfies that gate, and the fresh independent judge returned PASS for scoped Test Mode financial hardening. The local tester passed focused SQLite 56/373 but could not access private synthetic DB credentials under its role. Claude's uncommitted API files are preserved and excluded from Codex commits. Mac zrok remains unenabled; no tunnel is open. Earlier Windows real Razorpay Test Mode webhook/redelivery PASS remains valid. Keep Live Mode, mobile payments and paid Agora calling disabled. Overall verdict: NOT READY.

## 2026-12-01T07:50:01Z macOS transfer correction

The older text below describes the Windows state before transfer and is retained as history. Current Git state: backend `a9c035e`, website `9ee4c6b`, app `544fe07`, all clean at takeover. The final hardening round is committed and pushed in backend `a9c035e`; `<COMMIT_PENDING>` in the Codex review brief is stale. Real Test Mode provider webhooks passed on the prior isolated stack; section 7 of `razorpay-test-mode-verification.md` records the event IDs. The macOS zrok account configuration and local runtime are not yet verified. Codex security review and macOS focused tests are in progress. Keep Razorpay Live Mode and mobile checkout disabled. Do not migrate the owner's database; use a named isolated synthetic database for financial concurrency.

- Start with `razorpay-checkpoint.md`, section "Final hardening round (2026-12-01)". Then `razorpay-security-issues.md` section 4.
- Commits: NOTHING IS COMMITTED in this round. Commit hashes are `<COMMIT_PENDING>` and are filled by the lead after the owner
  approves. Baseline already pushed: backend `d8df96d`, `e16e8dc`, `d1702c8`; website `9ee4c6b`; app `544fe07`.
- SEC-02 admin MFA (TOTP, step-up, lockouts, reset hierarchy, CLI reset and unlock): FIXED AND VERIFIED in code. Owner must accept
  the rollout (`razorpay-production-checklist.md` section 20.1).
- SEC-03 trusted proxies and payment limiters: FIXED IN CODE. PRODUCTION VERIFICATION PENDING (real edge test, section 20.3).
- SEC-04 client platform: FIXED (single app channel; mobile Razorpay stays disabled).
- Fraud controls, review workflow and payment discrepancies with controlled repair: in code, tested (see verification matrix section 16).
- REAL provider-originated webhook delivery: PASS on Test Mode (`razorpay-test-mode-verification.md`, section 7). Includes an
  unsigned-delivery failure (no secret in the Dashboard), a signed delivery, a refund clawback once, and a provider redelivery
  credited once. The 2xx delivery-log entries and the event ids for orders #33 to #35 are still to be recorded.
- INCIDENT (2026-12-01): a tester ran a migration rollback and migrate against the dev database `luvzy_db` by mistake. No data
  loss. Impact and backup are in `razorpay-security-issues.md` (INC-1). Tester briefs must now name the synthetic DB explicitly.
- SO-1 second model review: BLOCKED (OpenCode timeouts, Codex not installed). Codex handoff prepared:
  `docs/ai/latest-audit/codex-review-handoff.md`.
- Verdicts: Test Mode website payments conditionally ready (unchanged; the real webhook condition is now met, owner decisions
  remain). Live payments: NOT READY. Mobile billing: NOT READY (disabled by design). Overall LUVZY release: NOT READY (unrelated
  blockers: Agora staging, release signing, legal text, phone testing). Final ratings: lead, after the final judge (round 4).
- Nothing committed, pushed, deployed or switched to Live Mode. No `.env` opened, no secret written in any doc.

# READ FIRST — Razorpay security audit, 2026-12-01 (docs only)

- Payment audit records: `razorpay-security-audit.md` (start here), `razorpay-security-issues.md`, `razorpay-verification-matrix.md`, `razorpay-financial-concurrency.md`, `razorpay-test-mode-verification.md`, `razorpay-production-checklist.md` in `docs/ai/latest-audit/`.
- Operator guide (setup, env, endpoints, runbooks): `docs/razorpay-integration.md`.
- Nothing committed or pushed in any repo; owner approves every commit, push, deploy and Live Mode switch.
- Payment audit verdict: final judge round 3 PASS (deliverable); Test Mode website CONDITIONALLY READY; Live NOT READY. Real Razorpay webhook delivery still BLOCKED (owner: zrok + Dashboard).
- Overall LUVZY release: NOT READY, due to unrelated blockers (Agora staging, release signing, legal text, phone testing).

# Razorpay integration handoff — 2026-11-30 (Claude lead) — READ FIRST

- Checkpoint with full progress log, results and next task: `docs/ai/latest-audit/razorpay-checkpoint.md`.
- Operator guide: `docs/razorpay-integration.md` (env, endpoints, Dashboard, webhook, zrok, queue, scheduler, rotation, Play).
- All work is UNCOMMITTED in luvzy-backend, luvzy-website and luvzy-app; the owner must approve any commit/push/deploy/Live Mode.
- Verdicts: code gate PASS (judge). Test Mode: checkout + verify verified against real Razorpay TEST API on the isolated stack;
  real Razorpay->webhook delivery NOT yet verified (no tunnel). Live Mode: NOT READY.
- Android/iOS Razorpay OFF (server flags + Play enrolment flag + app compile-time `LUVZY_RAZORPAY_CHECKOUT`).
- AUD-023 QaStoriesVisibilityTest finfo failure unchanged; AGORA_PAID_ENFORCEMENT_VERIFIED unchanged (false).

# Windows round 3 handoff — 2026-11-29 (Claude lead) — READ FIRST

Commits (main, no force): backend `7858f77` AUD-029 chat limiter/broadcast scope, then the docs commit containing this file; website `5244fb1` AUD-029 post-send refresh, `24e2fdb` chat refresh run-again. Verdict unchanged: **NOT READY**.

Done: website workflows W1-W9 and 11 admin detail pages PASS on the isolated stack (details in current-task.md top section, verification.md last section); AUD-029 chat 429 fan-out fixed (tester, reviewer, security PASS; backend full suite 1082 tests/20533 assertions with only the AUD-023 Defender failure; website Vitest 443/443); wallet/earnings arithmetic cross-checked in DB; `deployment-checklist.md` written; AUD-026/027/028 logged.

Blocked: physical Android screen-by-screen run, because the phone was in personal use at 9% battery. Owner must hand it over charged, unlocked and untouched for 30-45 minutes. Then rerun: `. ~/.luvzy/android-env.sh; adb reverse tcp:8010 tcp:8010`, app `com.luvzy.luvzy_app` is installed (debug build against 127.0.0.1:8010). Test accounts: phone boy +918000000030, website girl +917000000030, girl role +917000000031 (demo OTP; per-phone cap 10 per hour).

Also done: API coverage matrix (`api-coverage-matrix.md`, 117/118 routes with evidence; 55 new tests for phone-link and other untested routes, all PASS; full suite 1137 with only AUD-023 failing); admin inventory rows updated.

Next (executable): Android run when the phone is free; website chat run-again done in website `24e2fdb`. Owner-blocked items unchanged (see round 2 below and deployment-checklist.md).

# Windows round 2 handoff — 2026-11-28 (Claude lead) — READ FIRST

Commits pushed to origin/main (no force): backend `3021a24`, `35ce21c`, `9487f38`, `c231213` (round 1), `3313eec` production hardening (AUD-024), `9cf78a2` checkpoints; luvzy-app `0e57d91`. Website unchanged `8926022`.

New this round: independent judge PASS on round-1 diff; admin session browser verification PASS (AUD-025); production config hardening AUD-024 (host/proxy trust, demo OTP opt-in, OTP caps, global security headers). **Local dev now needs `LUVZY_DEMO_OTP=true`** in `.env` for demo login, and `ADMIN_PASSWORD` must be at least 14 characters for `db:seed`.

Android: physical phone only (owner declined emulator/hypervisor). JDK 17 + SDK under `C:\Users\user\sdk`, env `. ~/.luvzy/android-env.sh`. Machine-local `~/.gradle/gradle.properties` caps Gradle heap at 2.5 GB (project file asks for 8 GB, which swaps this 7.7 GB PC). Debug build: `flutter.bat build apk --debug --target-platform android-arm64 --dart-define=LUVZY_API_BASE_URL=http://127.0.0.1:8010` (~8 min), then `adb reverse tcp:8010 tcp:8010`. The previous Nov-10 sideloaded dev build was uninstalled (signature mismatch). `assets/video/welcome.mp4` is referenced in `pubspec.yaml`/Welcome screen but missing from the repo (poster fallback shows; owner should commit the file from the Mac — AUD-026).

Isolated runtime stack for browser/device tests (session scratchpad `browser/run-stack.sh`; recreate if the scratchpad is cleared): `php -S` backend 127.0.0.1:8010 on SQLite (do not use `artisan serve` — it drops env overrides when `.env` exists), Reverb 127.0.0.1:8081, website Vite 127.0.0.1:5175, synthetic admins + 850 demo members, `LUVZY_DEMO_OTP=true`.

Remaining (owner-blocked): Agora REST/NCS credentials and project isolation (live calls, paid-boundary cut-off), Android release signing/package ID, iOS, final legal text, signed-out deletion path, staging deploy checks (TLS, TRUSTED_PROXIES/TRUSTED_HOSTS, Reverb client events `none`, mailer, workers/cron, backups), Linux/macOS run of the Defender-blocked upload test. Remaining (executable): finish mobile screen-by-screen and website↔mobile chat results, website workflow + admin detail pages results, then API matrix rows.

# Windows continuation handoff — 2026-11-28 (Claude lead)

Machine moved from macOS to Windows. Start here, then `current-task.md` (top section) and `verification.md` (last section). Verdict unchanged: **NOT READY** — owner blockers remain (isolated Agora staging/provider enforcement, Android/iOS devices, release signing/package ID, final legal text, signed-out deletion path, production infrastructure checks). Keep `AGORA_PAID_ENFORCEMENT_VERIFIED=false`.

How to run on this machine:
- PHP: `C:\Users\user\.config\herd\bin\php85\php.exe` (Git Bash: `/c/Users/user/.config/herd/bin/php85/php.exe`). Use `php.exe -d memory_limit=2G vendor/bin/phpunit`; `artisan test` does not forward `-d`. `php.bat` breaks on `|` inside `--filter`.
- MySQL: DBngin 9.7.1, 127.0.0.1:3306, root without password; other projects' databases live there, never touch them. App DB `luvzy_db` (owner `.env`, not committed). Financial race DB credentials: `C:\Users\user\.luvzy\financial-mysql.env`; load with `set -a; . /c/Users/user/.luvzy/financial-mysql.env; set +a`, then `php.exe -d memory_limit=1G vendor/bin/phpunit --filter FinancialMySql` (23 tests). The DB is never reset; tests use per-entity deltas.
- Website Vitest on Node 26: `NODE_OPTIONS=--no-experimental-webstorage pnpm exec vitest run --no-file-parallelism`.
- Flutter: `C:\Users\user\sdk\flutter-3.32.8\bin\flutter.bat` (not on PATH).
- Run one phpunit process per checkout at a time: `Storage::fake('local')` shares `storage/framework/testing/disks/local`, so parallel runs cause media test flakes.
- Expected local-only failure: `QaStoriesVisibilityTest` "php as jpg" 500 because Windows Defender quarantines the PHP-payload temp upload (AUD-023). The disguised-PHP upload rejection is therefore UNVERIFIED on this machine; confirm it on Linux/macOS or CI. Do not weaken or remove the test, and do not add broad Defender exclusions (owner instruction).

Commits (pushed to origin/main, no force, no deployment): backend `3021a24` admin session hardening + admin test fixes, `35ce21c` withdrawal REPEATABLE READ fixes + MySQL race tests, `9487f38` media GD/Windows fixes, then the docs commit that contains this file; luvzy-app `0e57d91` Flutter test path fix. Website unchanged at `8926022`.

Done this round: AUD-017 verified with follow-ups, AUD-018 MySQL race matrix 23 tests (10 consecutive clean runs after the fixture email fix), AUD-019 withdrawal snapshot races fixed, AUD-020 admin test regression fixed, AUD-021 GD re-encode loop fixed, AUD-022 Windows media portability, one Flutter test path fix. Issue rows in `production-audit-issues.md`.

Next candidates (not started): admin 17 NOT TESTED inventory pages and API rows at browser level on an isolated DB; Android SDK/emulator setup for device smoke if the owner approves the install; owner blockers above.

# English-only removal handoff — 2026-11-27

Implementation is complete in the shared dirty root worktree. Preserve all unrelated uncommitted files. No commit, push or deployment was made. The forward localization migration has already run on the local database; do not edit that migration or reset the database.

Backups: `/tmp/luvzy-english-only-20261127/source-before.tar.gz`, `/tmp/luvzy-english-only-20261127/translation-data.jsonl`, and `luvzy-backend/storage/app/private/localization-backups/before-english-only-20261127-024054-884369eb.jsonl`. Checksums and counts are in current-task.md and verification.md. Production migration will create its own private export before dropping schema.

English-only source: backend Laravel `lang/en`, static `resources/documents`, `LegalDocumentService`, `/api/v1/documents/{document}`; website `src/text` and `useLegalDocument`; Flutter `lib/core/text`. Removed language management, preference APIs, selectors, sync and old tests. Historical migration compatibility requires `app/Services/Localization/LocalizationCache.php` and `resources/i18n/languages.json`. Historical agreement acceptance locale/version columns remain as legal evidence; new code does not write them. Flutter framework localization delegates remain for native widgets.

Verification: backend 725 pass, two unrelated failures; website 438 pass before cache test correction, focused legal/round2 pass after, one unrelated Earnings route expectation failure; Flutter analysis and 260 tests pass; admin/web builds pass. Playwright guest pages pass English/no visible raw keys or language picker. Authenticated settings and real Flutter device not exercised. Details in verification.md.

Outstanding outside localization scope: missing `AdminDemoDataSeeder.php`, QA favorites city assertion, and website boy Earnings route test expectation. Check these separately before treating a whole suite as green.

## Final production audit handoff — 2026-11-28

The three stale test problems above were corrected during the subsequent authorized production audit. Backend full suite now passes 1,027 tests/20,113 assertions, website 442/442, Flutter 264/264. Independent focused tester passed 39/416; independent judge confirmed token scope and found no new concrete high code defect. See [final report](production-audit-final.md), [issue tracker](production-audit-issues.md), [inventory](production-audit-inventory.md), and [verification](verification.md). Preserve the extensive preexisting dirty worktree; no commit, push, production deployment or real-user data reset was made.

Call billing reversal, host receivable and default-off paid Agora containment were implemented. The new forward reversal migration was applied only to a backed-up synthetic SQLite audit database; production MySQL was not changed. Release-blocking work requires an isolated Agora staging project with verified Co-host media privileges and paid-horizon cut-off, MySQL concurrency tests, mobile devices, owner release signing/package ID, final legal text, and production worker/TLS/backup monitoring checks. Keep `AGORA_PAID_ENFORCEMENT_VERIFIED=false` until live provider checks pass. Android release build script succeeded with production plugin registration retained, but the APK is debug signed and was not installed on a device. Final verdict remains **NOT READY — CRITICAL BLOCKERS REMAIN**.

The final browser inventory now records admin 24 PASS/17 NOT TESTED at page-loading level, website 31 PASS/4 BLOCKED at route loading/redirect level, Flutter 24 NOT TESTED on device, and API 1 PASS/2 FIXED AND VERIFIED/115 NOT TESTED individually. These counts do not mean complete control/CRUD coverage. All audit browser tabs opened in the final pass were closed and the isolated backend/Vite servers stopped.
