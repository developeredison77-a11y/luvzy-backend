# Browser verification — website pages and localization

Date: 2026-11-25T01:27:40+00:00. Local environment only (`localhost:5173` website, `localhost:8002` API); no production accounts or writes.

## Follow-up after the all-locale fix — 2026-11-25

- Added migration `2026_11_25_000010_insert_configured_locales`; applied only to the local Laravel environment. It inserts missing configured language reference rows and preserves existing/admin-controlled rows. Production database was not touched.
- Browser language list and versions both returned HTTP 200 with 23 locale entries. Every locale bundle returned HTTP 200, matching its requested code and configured direction. All non-English bundles clearly report `uses_english_fallback=true`; English reports false. Unknown codes remain 404.
- Playwright browser run opened the existing picker, found all 23 language options, selected all 23 in turn, and confirmed each document `lang` and `dir`. Urdu, Sindhi (`sd-Arab`) and Kashmiri (`ks-Arab`) applied `dir=rtl`; the other 20 applied `ltr`. No browser runtime errors; one expected signed-out `/auth/me` request returned 401.
- Browser API sweep checked all 4 legal/FAQ endpoints for all 23 requested locales (92 requests). Every request returned HTTP 200; legal section counts remained Terms 22, Privacy 19, Guidelines 18, FAQ 44. Non-English legal content explicitly reports English fallback (`locale=en`, `requested_locale=<requested>`, `is_fallback=true`).
- Previous 35-route website walkthrough remains the route baseline below. This follow-up verifies locale selection and content endpoints across all configured locales, not 35 separately translated pages: non-English translations are not yet published, so the visible text is the English fallback.
- Automated verification: `php artisan test --compact tests/Feature/Localization` — 279 passed, 5,313 assertions; website `pnpm exec tsc --noEmit` — passed; `pnpm exec vitest run tests/i18n` — 177 passed. Flutter tests/analyze could not run because the installed Flutter VM requires macOS 14 and this host reports macOS 13.

## Results

- Desktop (1280px): visited `/`, `/welcome`, `/login`, `/register`, `/home`, `/featured-spotlight`, `/u/1`, `/home/profile/1`, `/discover`, `/explore`, `/profile/1`, `/likes`, `/matches`, `/online`, `/chats`, `/chats/1`, `/calls`, `/earnings`, `/wallet`, `/coin-packages`, `/host-plans`, `/premium`, `/notifications`, `/profile`, `/edit`, `/settings`, `/safety`, `/contact-us`, `/contact-us/1`, `/verification-pending`, `/terms`, `/privacy-policy`, `/community-guidelines`, `/help`, `/delete-account`. Public routes rendered; protected routes redirected to `/login` while signed out. Legacy redirects behaved as configured. No route caused horizontal overflow.
- Tablet (768px) and mobile (390px): public routes `/`, `/login`, `/register`, `/contact-us`, `/terms`, `/privacy-policy`, `/community-guidelines`, `/help`, `/delete-account` rendered with no horizontal overflow.
- Language picker lists **English only**. Browser DOM reports `lang=en`, `dir=ltr`. Public language/version APIs list only English active. English bundle returned HTTP 200 with 1,888 messages. Each of the other 22 configured locale bundle requests returned HTTP 404 `locale_not_available`; no non-English translation can be selected or browser-verified.
- Legal document APIs returned English with HTTP 200 for all four documents and all queried locales (en, ml, hi, ur, sat-Olck). Non-English responses mark `is_fallback=true`, `locale=en`, `requested_locale=<requested>`, `binding_locale=en`. No translated output is present.
- `/terms`: 22/22 API section IDs rendered in DOM; Privacy Policy 19/19; Community Guidelines 18/18; Help/FAQ 44/44 questions rendered. FAQ “Expand all” opened all 44 entries. Legal documents' API hash/version reported `2026-11-24` / `590e757a…`.
- Browser snapshot on the public Help/Delete Account pages had no console errors. The earlier API 500/401 observation was transient; subsequent direct API/browser requests returned language/version HTTP 200 and unauthenticated `/auth/me` remains 401.

## Blockers and findings

1. **All-language verification BLOCKED:** 22 locales are inactive/unpublished and their bundles return 404. UI/API behavior can only be verified for English plus the explicit English legal-document fallback. RTL and regional-script rendering cannot be verified via the product selector.
2. **Authenticated pages NOT VERIFIED:** the browser had no signed-in session; protected routes correctly redirected to login. `/auth/me` returned 401. Member workflows, Settings, wallet, calls, and host earnings need an authorized test login before their rendered contents can be reviewed.
3. **Legal content incomplete:** Terms and Privacy responses visibly include `[INSERT VERIFIED LEGAL ENTITY / INDIVIDUAL OPERATOR]` / `[INSERT BUSINESS ADDRESS AND COUNTRY]` placeholders. Counsel/operator details must be finalized before release.
4. **Delete-account recovery is incomplete:** page states “The recovery form is not connected yet.” This branch does not submit an account recovery request.
5. Browser confirms rendering/anchors and the FAQ expand interaction, not the correctness of every legal claim or all CTA backend effects.

No source, locale, account or database state was changed.
