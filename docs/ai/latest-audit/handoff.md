# Windows continuation handoff — 2026-11-28 (Claude lead) — READ FIRST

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
