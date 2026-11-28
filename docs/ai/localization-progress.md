# Luvzy localization progress — 2026-11-26

Scope: 13 languages requested for backend, admin, website, and Flutter. This supersedes the older seven-language note in `current-task.md`. Existing unrelated uncommitted work is preserved.

| Phase | Status | Evidence / next work |
|---|---|---|
| 1. Audit | COMPLETE | Existing backend DB, admin UI, public bundles, publish workflow, website i18n store, and Flutter cache/locale controller reused. English catalogue has 3,519 keys. Non-English values are drafts or absent. |
| 2. Backend architecture | IMPLEMENTED, TARGETED TESTS PASS | Added six locale specs and additive restoration migration; local migration ran. Existing admin data survives unarchiving. Canonical codes can be added without catalogue/client edits. English remains the global fallback; registration choice is the per-user default at login. |
| 3. Admin | EXISTING, TESTS PASS | Existing language and translation screens, ordering, completion, import/export and publish workflow reused. New-code creation and public bundle verified by test. |
| 4. Website | IMPLEMENTED, TESTS PASS | Existing bundle consumer reused; number/INR formatting now follows selected locale while keeping English display. Browser picker showed 13 languages; Urdu set `lang=ur`/`dir=rtl`; English restored. |
| 5. Flutter | PARTIAL, RUNTIME UNVERIFIED | Existing bundle/cache/RTL system reused. Added locale-aware number, INR, date-of-birth and chat-time formatting with existing `intl` 0.20.2. Installed Flutter VM needs macOS 14, host is 13.7.8; tests/analyzer unavailable. |
| 6. Translations / notifications | IN PROGRESS; HUMAN REVIEW PENDING | English is published. New AI drafts cover registration, payment checkout, withdrawal labels, and OTP SMS in all 12 non-English languages; exact-source draft reuse added more keys for six languages. All remain drafts and unpublished. Other modules remain incomplete. |
| 7. End-to-end | PARTIAL | Backend and website checks below; mobile runtime, cross-device live account, push delivery, translated layout/overflow and legal review remain unverified. |

## Coverage

- English: 3,519/3,519 source keys, published version 1.
- Malayalam, Hindi, Tamil, Kannada, Telugu, Bengali: each 321/3,519 valid **draft** keys (183 `common`, 138 `home`); 3,198 missing per language. None published or active.
- Marathi, Gujarati, Punjabi, Urdu, Odia, Assamese: each 0/3,519 draft keys; 3,519 missing per language. None published or active.
- Every other module has 0 non-English draft keys. Total missing non-English values: 40,302. Draft validity does not establish linguistic accuracy; native and legal review are required.

## Verification

- Backend localization/admin suite: 358 passed, one stale seven-language assertion failed; corrected Punjabi expectation, then `LanguagePreferenceTest` passed 14/14. Targeted language, migration, public API and admin tests: 60/60 passed, plus migration regression 13/13. Pint, PHP syntax, JSON and `i18n:validate` passed. Completeness check reports 12 incomplete locales as expected.
- Website: 184 localization tests passed before number-format change; focused format tests 7/7, TypeScript and production build pass after change. Build reported its existing large-chunk advisory. Live picker and RTL checks passed. English page copy remained unchanged. Live API returned 13 locales, `en,ml` first, Urdu RTL, Urdu bundle revision `0.1` with English fallback.
- Flutter: `pubspec.yaml`/lockfile YAML and `intl` dependency match; SDK APIs verified in installed sources. Dart/Flutter runtime verification blocked by macOS version.
- No deployment, production migration, non-English publication, or human translation approval.

## Next work

The owner can provide approved translation files; their paths/attachments and covered languages/modules are pending. Validate their source text, placeholders, plural forms and review provenance before import. Then import through the existing admin workflow, publish per language, and rerun browser/mobile/device and notification checks. Full completion cannot be claimed until these gates pass.

Safety: no production migration applied, no non-English draft marked reviewed or published, and no UI redesign. Backups: `/tmp/luvzy-l10n-20261126-phase2-backup/`, `/tmp/luvzy-l10n-20261126-phase5-backup/`.

## Translation generation checkpoint — 2026-11-27

- User authorized AI generation without separate approved files. English source catalogue validated at 3,519 keys; English remains the only published locale and the fallback. No English strings or app UI changed in this batch.
- Added 833 missing AI draft values to the existing `luvzy-translations/1` draft files and imported them into the **local** backend database using `i18n:import-drafts`. Existing entries were preserved; importer protects edited, in-review, and approved values. No draft was approved, activated, or published.
- 78 core common UI drafts added for mr/gu/pa/ur/or/as; another 60 exact-source matches reused across those six languages.
- Exact English-source matches to existing draft phrases: 341 added for ml/hi/ta/kn/te/bn. Registration: all 20 keys now have draft values for each of the 12 non-English languages. Payments: 2/2 per language; withdrawals: 8/8 per language; OTP SMS: 1/1 per language. Legal documents, wallet, earnings, notifications, and most other modules remain incomplete; financial and consent text requires specialist human review.
- Current draft coverage: ml **405/3519**, hi/ta/kn/te/bn **406/3519 each**, mr/gu/pa/ur/or/as **54/3519 each**. Missing: **39,469** non-English values. **No non-English language is complete or published.** Linguistic accuracy, SMS provider templates, live notifications, and translated layouts are unverified.
- `php artisan i18n:validate`: 180 files, 0 errors, 0 warnings. Local DB draft counts match file counts for all 12 languages. `i18n:import-drafts` reported 0 rejected on new batches. Existing website/mobile runtime checks were not repeated because no client code changed.
- Draft file backups: six modified registration files at `/tmp/luvzy-l10n-registration-backup-20261127/`; six extended common files at `/tmp/luvzy-l10n-exact-reuse-backup-20261127/`. Previous backups remain above. Remaining work: generate and validate missing modules in bounded batches, obtain native/legal/financial review, then publish and run full end-to-end checks. Do not use incomplete drafts as production translations.

## 2026-11-27 — five-language scope and live switching fix (supersedes earlier scopes)

Current requested order: **en, ml, ta, te, kn**. English is the fallback. Earlier 13-language coverage and “all drafts/unpublished” statements above are historical and no longer describe the local installation.

| Phase | Status | Evidence / remaining work |
|---|---|---|
| 1. Retire other languages | COMPLETE locally | Backed up 19 retired language rows and 1,136 translation values, then removed them from the local DB and source drafts. Current DB/API list is exactly en/ml/ta/te/kn. Migration resets retired user preferences to English; regression test passed. No production migration run. |
| 2. Switching/publication | PARTIAL | Root cause: target groups were unpublished and languages inactive, so bundles served English. Published complete ordinary `common` and `home` groups using existing publisher, activated four languages locally, and confirmed live navigation changes in all four. Other groups still fall back to English. |
| 3–6. ml/ta/te/kn complete catalogues | INCOMPLETE | See counts below. No complete non-English language. Do not claim full localization or publish sensitive text without human approval. |
| 7. Website/Flutter integration | PARTIAL | Clients reject retired codes and clear retired local preferences/caches; website targeted suite passes. Flutter analyzer/runtime unavailable on macOS 13 with installed SDK requiring 14. Existing hardcoded strings and screens have not been completely audited. |
| 8. Website browser verification | PARTIAL | Only public landing route, picker, nav/title switching in five locales checked. Hero remains English in four non-English locales because `auth` group is incomplete. Authenticated routes need test accounts and translated groups. |
| 9. Mobile device verification | UNVERIFIED | No usable simulator/device or Flutter SDK runtime on this host. |
| 10. Final fixes/reverification | PENDING | Complete catalogues, publish ordinary groups, obtain sensitive copy review, then verify all pages/screens. |

### Local catalogue and publication counts

| Locale | Present / 3,519 | Published ordinary keys | Draft keys | Missing keys |
|---|---:|---:|---:|---:|
| en | 3,519 | 3,519 | 0 | 0 |
| ml | 405 | 321 | 84 | 3,114 |
| ta | 406 | 321 | 85 | 3,113 |
| te | 406 | 321 | 85 | 3,113 |
| kn | 406 | 321 | 85 | 3,113 |

`common` (183 keys) and `home` (138 keys) are the only non-English published groups. AI publication retains `origin=ai_draft`, `reviewed_by_admin_id=NULL`, `reviewed_at=NULL`, with a human-review-pending note. Publication workflow rejects incomplete, stale, edited, in-review or sensitive groups. The remaining four catalogues contain **12,453 missing values**. Legal, financial and consent translations require human approval; they were not published. Existing English fallback is intentional until remaining groups are complete.

### Browser route checklist

- PARTIAL in all five, desktop: `/` picker lists five in order; nav/title changes for ml/ta/te/kn; no horizontal overflow observed. FAIL for full-page localization: landing hero remains English. Representative screenshots: `/Users/edisonkpaul/Documents/Own/luvzy/.playwright-mcp/{ml,ta,te,kn}-landing-partial.png`. Existing guest `/auth/me` 401 observed; no localization-specific console error confirmed.
- UNTESTED public pages: `/login`, `/register`, `/contact-us/:reference?`, `/verification-pending`, `/privacy-policy`, `/terms`, `/help`, `/community-guidelines`, `/delete-account`.
- UNTESTED protected pages (no browser test account in this pass): `/home`, `/featured-spotlight`, `/u/:id`, `/home/profile/:id`, `/explore`, `/likes`, `/matches`, `/online`, `/chats`, `/chats/:id`, `/calls`, `/earnings`, `/wallet`, `/host-plans`, `/notifications`, `/profile`, `/edit`, `/settings`, `/safety`.
- UNTESTED redirects: `/welcome`, `/discover`, `/profile/:id`, `/coin-packages`, `/premium`; no page content of their own.
- Mobile responsive checks, dialogs/toasts/forms per route, admin browser and Flutter screen-by-screen checks remain UNVERIFIED.

### Verification and rollback

- Local DB/API: five languages in order; non-English bundles revision `2.1`, translated `common`/`home`, remaining groups English fallback. Historical restore migration rerun twice without recreating retired codes. Local migration backup is `storage/app/private/localization/retired-languages-20261126-212129-ede5b9a5.jsonl` (private mode 0600; contains user IDs; do not publish).
- Backend localization/admin/unit final run: **427 passed, 6,342 assertions**. `i18n:validate`: 84 files, zero errors/warnings. Pint on scoped backend source: PASS.
- Website localization/UI targeted suite: 178/178 passed. TypeScript: PASS. Flutter runtime/analyzer: UNVERIFIED due to SDK/host incompatibility.
- Persistent source backup: `storage/app/private/localization/source-before-five-languages-20261127.tar.gz` (mode 0600); temporary copy: `/tmp/luvzy-five-language-20261127/source-before.tar.gz`. It includes removed draft files and pre-change configs. Test/record backups in `/tmp/luvzy-five-language-20261127/`. Database backup above. Revert source from the tar only after inspecting each path; restore DB rows from the private JSONL only in a controlled recovery transaction. No unrelated user data was intentionally changed.
- Changed areas: backend language catalogue/drafts, migration, admin language restrictions, publication command/review timestamp, localization tests; website i18n cache/store and tests; Flutter locale/cache/repository/controller/theme; this checkpoint and continuity records. No production deployment, app source redesign, or external model request.
- Next: finish English-key audit and four language catalogues module by module, publish validated ordinary groups, obtain human approval for sensitive copy, then browser and device verification. Do not use these partial bundles as evidence of complete localization.

## 2026-11-27 — Malayalam continuation (current checkpoint)

- Scope: Malayalam only. Five-language configuration and other locales unchanged. English source remains 3,519 keys. Local Malayalam DB: **487 approved/published, 70 drafts, 2,962 missing**; published version 4. `common` 183, `home` 138, `auth` 152 and `registration` 14 are live. The other groups remain incomplete.
- `auth`: completed 154 draft values in the existing catalogue; validated all placeholders. Published 152 ordinary keys via the existing versioned workflow. Two financial-copy keys remain drafts and use English fallback pending human approval (`auth.landing.clear_text`, `auth.landing.faq4_answer`).
- `registration`: published 14 existing ordinary AI drafts. Six consent/privacy claims remain drafts with English fallback pending human approval (`registration.form.adult_consent`, `_app`, `_error`, `registration.form.notifications`, `_app`, and `registration.form.secure_message`). AI origin and null human reviewer metadata are retained.
- Publication now permits complete ordinary keys within a mixed group while excluding sensitive draft values; admin publication remains strict. Backend targeted tests: `PublicI18nApiTest` and `AiUiPublicationTest` **21 passed, 294 assertions**. The versions endpoint now uses `public, no-cache` with ETag revalidation; the previous five-minute freshness cache delayed newly published translations. Bundles remain revision cached.
- Browser: Malayalam landing hero changed to Malayalam after `auth` publication; desktop and 390px mobile screenshots: `.playwright-mcp/ml-landing-auth-published.png` and `.playwright-mcp/ml-landing-auth-published-mobile.png`. No landing horizontal overflow observed. `/login` rendered Malayalam labels and buttons. `/register` was inspected before the version-cache fix and still showed stale English; **reverification required**. No other route has been verified in this continuation. Flutter analyzer/device remain blocked on macOS 13 by installed SDK requiring macOS 14.
- Literal key-reference audit across website and Flutter found no unknown catalogue keys; dynamic references and hardcoded English have not been fully audited. No external translation model was called. Most ordinary Malayalam catalogue keys and page verification remain incomplete.
- Backups: `/tmp/luvzy-ml-20261127/` contains pre-edit auth/registration catalogue, publisher, validator, command, version controller, test and checkpoint copies. Existing private five-language source and retired-data backups remain above. No production deployment.
- Next: reverify registration bundle refresh, complete Malayalam group by group, publish eligible ordinary values, audit remaining hardcoded text, run full relevant checks, and browser/device verification. Do not start Tamil.
