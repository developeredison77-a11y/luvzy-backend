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
