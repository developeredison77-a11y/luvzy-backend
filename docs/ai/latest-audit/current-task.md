# Current task — English-only removal

## 2026-11-28T00:13:08Z continuation takeover

- Owner: Codex lead; risk level 3. This is continuation of the production audit below, not a new audit. Branch `main` remains at `577f06e`, with one worktree and 1,382 dirty entries (the prior audit's final count). Prior owner, English-only and audit edits are preserved; no reset, stash, commit or deployment.
- Recovered source and records: prior final report/inventory/issue tracker agree with the call reversal migration, paid-call readiness flag, Android release script and saved verification evidence. Prior browser/API route statuses are narrow load/redirect evidence, not workflow certification.
- Recoverable local scoped checkpoint: `/tmp/luvzy-audit-checkpoint-20261128.tar.gz` contains 40 audit files; SHA-256 `aa7f3c1e85310489f2895c6df2f9ff0a97e9e5548701bb1dea254775aae5fdf3`. Full Git state manifest: `/tmp/luvzy-audit-resume-snapshot-20261128.txt`, SHA-256 `3c19420b73572410b8d495720799bb63dcdd47037ab5b4ca7605726a6957a336`. Neither artifact includes `.env`, signing keys or unrelated untracked owner files.
- Next: isolated MySQL financial tests and security review in disjoint team workstreams; lead inspects Agora provider prerequisites without enabling paid calls, then rotates to browser/API/Flutter/release work.

## 2026-11-28 continuation checkpoint — provider contract and independent reviews

- Agora: Local RTC App ID/certificate keys exist, but isolation is not established. REST Customer ID/Secret, RTC NCS signing secret and the paid-enforcement readiness flag are absent; flag remains false. Agora's published kicking-rule body requires `time`, while this code sent `time_in_seconds`. Corrected service, mocked request-shape test and `.env.example`; focused AgoraChannelBanTest PASS 27/188; scoped Pint and diff check PASS. Provider behavior remains BLOCKED. Exact owner setup and acceptance matrix: `docs/ai/agora-staging-verification.md`.
- Security specialist independently reproduced a HIGH admin session-revocation defect: original file-session cookie still returned dashboard 200 after successful password reset. Separate backend developer is fixing it in admin auth files/tests; no acceptance yet. Other focused defensive suites: 225 tests/1769 assertions PASS on synthetic SQLite; this is not exhaustive penetration coverage.
- Isolated MySQL 8.0.33 work: unique synthetic database migrated through `2026_11_28_000001_create_call_minute_reversals`; new two-process wallet tests 3/17 PASS, default SQLite skips them. Synthetic dump restored to a second isolated DB; all 67 table row counts and selected financial rows matched. Broader call/chat/reversal/withdrawal races and forced lock overlap remain open.
- Android/Flutter specialist owns release signing preparation, APK size analysis and notification category parity in `luvzy-app`; lead owns Agora, audit records and later browser/API work. External inputs requested asynchronously: isolated Agora staging project, final Android application ID and device, legal reviewer. No secret values requested in chat.

- Owner: Codex. Risk: level 3. Status: implementation complete; verification limits recorded.
- Goal: remove backend, admin, web and Flutter multilingual support while preserving English text, legal consent, business logic and UI.
- Baseline: shared root worktree already extensively dirty. Existing localization is uncommitted alongside unrelated work; do not reset or revert it.
- Backups: `/tmp/luvzy-english-only-20261127/source-before.tar.gz` and `/tmp/luvzy-english-only-20261127/translation-data.jsonl` (SHA-256 `e7c00a438c598f3b76ba67d8edd7c2e9c044220d8685ae6def684229960d7d2f`).
- In progress: dependency map and English catalogue reuse.
- Next: implement English-only source paths and forward DB cleanup, then verify.

## 2026-11-27T02:42Z checkpoint

- Backend: static English Laravel messages and legal documents, old localization admin/API/runtime removed; forward migration applied to local DB after export. Historical migrations need a no-op `LocalizationCache` compatibility class and `resources/i18n/languages.json` to rebuild fresh databases.
- Website: static English formatter, no picker/sync/header; TypeScript passes. Functional tests and browser verification pending.
- Flutter: static English text helper, no language state/picker/header; analyzer passes, 260 tests pass. Device verification pending.
- Local DB post migration: 8 translation/preference tables absent, `user_notifications.i18n` absent, 0 localization permissions, 6786 notifications retained. Backup: `luvzy-backend/storage/app/private/localization-backups/before-english-only-20261127-024054-884369eb.jsonl` SHA-256 `48cc4130dc27f9c715f39ae0a1e9d345346538a2f2be466c7054397ff26f4f06`.
- Next: finish website tests, replace static keys with English literals, run full backend checks and Playwright.

## 2026-11-27T03:03Z checkpoint

- English literals now replace simple static keys in website and Flutter; dynamic messages retain fixed English formatters for variables, links and plurals.
- Removed stale website legal language state/notices and unused Flutter i18n raw request helper; pruned Flutter alternate-language typography and plural rules. Framework Flutter localization delegates remain for native widgets.
- Playwright MCP guest inspection: home, login, registration, help, terms, privacy, guidelines and settings redirect render English; no visible raw key or language selector. Authenticated settings not yet exercised.
- Verification in progress: full website Vitest/build, Flutter tests, backend full suite. Current backend full-suite failures before these final runs were unrelated missing AdminDemoDataSeeder and a QA favorite expectation; affected localization test expectations were corrected.

## 2026-11-27T03:08Z verification checkpoint

- Flutter analysis and 260 tests pass. Website TypeScript/build pass; focused legal tests pass after English cache-key expectation update.
- Backend suite has 725 passing tests and two unrelated failures: absent `AdminDemoDataSeeder.php` and QA favorites assertion. Website full suite has one unrelated Earnings route expectation failure after focused rerun (boy is redirected Home).
- Fresh Playwright legal page has no Hooks warning, raw keys or language control; signed-out `/auth/me` 401 remains expected.
- Remaining: final source/reference check, close Playwright, record limitations and handoff.

# Current task — final production readiness audit — 2026-11-27T13:27Z

- Owner: Codex lead. Risk level 3. Status: discovery and baseline underway.
- Goal: evidence-backed production audit and fixes across Laravel/admin, website, Flutter, internal wallet/earnings, chat, Reverb, Agora, database and deployment readiness. Payment/payout provider integration excluded.
- Acceptance: issue tracker, route/page/screen inventory, reproduced P0/P1 fixes with regressions, independent tester/reviewer/security/judge, browser and device runtime evidence where available, explicit release verdict and evidence-based ratings.
- Baseline: shared root `main` at `577f06e`, 1374 dirty entries before this task; root `git diff | shasum` `2519b51f72c204642ad01075f92ab979b188a580`. Do not revert prior work. Prior English-only cleanup and its local forward migration remain in place.
- Team: security and financial/database read-only audits running in parallel. Lead owns architecture/inventory, baseline verification, issue triage and scoped implementation. No overlapping write scopes.
- Inventory: `docs/ai/production-audit-inventory.md` generated from active routes/source. Presence does not equal runtime PASS.
- Next: run baseline critical suites, inventory deployment/runtime resources, triage read-only reports and reproduce findings before edits.

## 2026-11-28 checkpoint

- Isolated SQLite database and separate backend/Vite servers were created for browser work; synthetic boy, girl and admin accounts only. No production or local MySQL data changed in this audit.
- Browser: guest pages and 19 admin navigation pages rendered; admin login, direct-URL guest redirect, girl verification, boy/girl OTP login and profile edit exercised. Two separate browser profiles exchanged chat messages and displayed a valid 20-message allowance at zero coins. Zero-balance call dialog showed required 40 coins and recharge. Reverb transport, Agora media, mobile device and exhaustive CRUD still unverified.
- Two P1 call findings: paid token/readiness containment implemented and call test group passed; late-leave debit/earning reconciliation in progress. Provider-side paid-horizon termination remains a launch blocker until tested against Agora.
- Additional confirmed Home city/list mismatch fixed with regression. Flutter notification pagination/retry implemented; analyzer, 262 tests and debug APK build passed; independent review in progress.
- Composer production audit found five Symfony advisories; dependency update pending. Public legal text still draft. See `production-audit-issues.md`.

## 2026-11-28 final verification checkpoint

- Late provider leave reconciliation and paid-call readiness containment are implemented with additive migration, reversal/receivable accounting and focused regressions. Independent financial and security reviews completed; live Agora enforcement, MySQL concurrency and provider-side token privilege behavior remain unverified.
- Symfony production lock advisories fixed; Composer production audit reports zero advisories. Website Vitest serial run passed 442/442, Flutter serial run passed 264/264, both frontend production builds passed, and Flutter analysis passed. Full backend rerun and Android release build are currently running.
- Browser verification used isolated SQLite and synthetic accounts. Two authenticated sessions passed private Reverb channel authorization and real-time message delivery/reconnect in local Reverb. Actual Agora media, mobile device interoperability and exhaustive page CRUD remain outstanding.
- Full backend first completed run: 1025 passed, two stale profile eligibility test assumptions failed. Affected tests were corrected to match the documented adulthood rule and city requirement and passed 38/38. Full rerun is in progress.
- Android release build initially failed because Flutter 3.32.8 generated a Java registrant referencing dev-only `integration_test` while release Gradle omitted its class. `tool/build_android_release.sh` now filters only dev-plugin registrations; the script built a 309.3 MB APK and the compiled registrant retains production plugins. Device installation and production signing remain blocked.
- A second isolated browser pass loaded all 19 admin primary navigation pages plus coin-package detail, and exercised load/redirect states for all 31 nonblocked website routes. Four public legal/deletion routes remain blocked for content/workflow. Mobile/tablet CSS widths showed no overflow on selected admin/website pages. The fast initial website sweep hit the expected 120/minute API throttle; affected views were revisited after reset. Screenshots, route statuses and limits are in the final report and inventory. Audit browser tabs and local servers were closed/stopped.
