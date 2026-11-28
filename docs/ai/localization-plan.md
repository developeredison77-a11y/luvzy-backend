# Localization plan (architect, 2026-11-24) — reference for all work packages


STATUS: PASS (the design is complete; the owner decisions listed under RISKS do not block Phase 2)

SUMMARY:
The backend becomes the only source of truth for languages and text. English text lives in one key catalogue in the backend (`resources/i18n/catalogue/en/*.json`) and is synced into the database. Admins move translations through draft → in review → approved → publish. Each publish makes a new, unchangeable version per language, stored as one JSON block per module. Public APIs serve whole-language bundles and legal documents, never single keys, with ETag and caching.

On the server, a database-backed Laravel translation loader localizes `__()` text, validation errors, toasts and notifications into the recipient's language. Website (zustand) and app (riverpod) ship only a build-generated English fallback, cache bundles locally, and switch language instantly.

Legal documents become a structure file plus catalogue keys. The rendered English Host Terms section must hash to `config('legal.host_terms.sha256')`. Publishing English, rolling back English, and accepting the Host Terms are all blocked if that hash would not match.

FINDINGS:
- **Host Terms identity:**
  - `luvzy-backend/config/legal.php:10-15` holds the literal version `2026-11-24` and sha256 `590e757a…`.
  - `app/Services/Legal/HostTermsService.php:139-150` stores the config hash as evidence.
  - Drift tests read the website JSON: `tests/Feature/HostTermsAcceptanceTest.php:500-507` and `luvzy-website/tests/hostTerms.test.tsx:79-81` (`sha256(JSON.stringify(section))`).
  - The hash is order- and shape-sensitive, so rendering must keep the exact key order and fields.
- **Patterns to reuse:**
  - New permissions are added in a migration (`database/migrations/2026_11_22_000001_create_support_chat_tables.php:46-61`) and mirrored in `database/seeders/AdminAccessSeeder.php:13-60`.
  - Routes are gated with `admin.permission:*` (`routes/web.php`).
  - Navigation items carry a `permission` (`resources/js/components/admin/AdminLayout.tsx:11-38`).
  - Changes are audited with `AdminAuditService::record`. Its `redact()` (`app/Services/Admin/AdminAuditService.php:44-48`) drops any array key matching `/message|body/`, so audit payloads must use `value` and must never use translation keys as array keys.
  - Drag reorder follows `CoinPackageController` and `CoinPackages/Index.tsx`.
- **Route files:** API routes are split by `require` (`routes/api.php:142-143`). Commands in `app/Console/Commands` are found automatically (`Application.php:244`). Laravel's `cache.headers` middleware respects an ETag we set and answers 304 itself (`vendor/.../SetCacheHeaders.php:65-78`).
- **Today's state:**
  - There is no `lang/` directory; `config/app.php:81-83` sets locale `en`.
  - Across `app/` there are 292 `'message' =>` / `withMessages` / `abort` sites in 58 files, and 18 `notify(` call sites.
  - `MemberNotificationService::notify` (`:60-67`) stores already-written title and message text.
  - `ApiActionToast.php:45-90` has hardcoded toasts.
  - `TwilioSmsOtpSender.php:37` has a hardcoded SMS body.
- **Locks and payloads:**
  - `EnsureVerifiedMember.php:34-42` allowlists exact route names. A new language-preference route must be added there, or pending and locked hosts cannot change language.
  - The member payload is built in three places: `CustomerAuthController.php:76-96`, `WebsiteOtpAuthController.php:109` and `AppAuthController.php:106`.
  - Registration: `Website/Auth/RegisterCustomerRequest.php:20-29` and `CustomerRegistrationService.php:52-105`.
- **Clients that depend on English message text (breaks under localization):**
  - Website `App.tsx:349` (`message === ACCOUNT_INACTIVE_MESSAGE`, defined at `customerApi.ts:250`; backend `EnsureActiveMember.php:47` has no `code`).
  - Website `App.tsx:1511` (`message.includes('18 or over')`; backend `StoryAccessService.php:16`).
  - App `session_controller.dart:134` (`message == 'Unauthenticated.'`).
- **Website:**
  - `main.tsx` renders `<App/>` directly; all requests go through `request()` in `customerApi.ts:275-300` with `credentials: include`.
  - zustand stores follow `walletStore.ts`.
  - Legal pages import JSON statically (`TermsOfServicePage.tsx:3`).
  - `index.html` has `lang="en"`.
  - CSS uses negative letter-spacing everywhere (`styles.css:3`), which breaks Arabic letter joining and crowds Indic scripts. Google Fonts DM Sans/Outfit are Latin-only (`help-faq.css:1`).
  - `config/cors.php` has `exposed_headers: []`.
- **App:**
  - `lib/core/localization/app_locales.dart` supports only `en_IN`.
  - `main.dart:34-42` has no `localizationsDelegates`.
  - `customer_api.dart:136-140`: `ApiResponse` has no headers (needed for ETag); headers are built at `:428-445`.
  - `shared_preferences 2.5.3` is present; `path_provider` is not.
- **Flutter 3.32.8:** Material localizations cover 14 of the 23 languages. Not covered: `kok sa sd mai doi ks mni brx sat`. `flutter_localizations` pins `intl 0.20.2`, which comes in indirectly.
- **CLDR plural rules (checked with Node ICU 78):**
  - `en`, `ur`: one when i=1 and v=0.
  - `ml ta te mr or ne sd ks brx`: one when n=1.
  - `hi kn bn gu as kok doi`: one when i=0 or n=1.
  - `pa`: one when n=0..1.
  - `sat`: one when n=1, two when n=2.
  - `sa mai mni` have no CLDR data; `Intl.PluralRules` silently falls back to en-US. So all three platforms must share our own rule table.
- **Not translatable:** profile interests are free text (`UpdateProfileRequest.php:31-32`), so they are user-generated content. The `interests` table is the "send interest" feature.

FILES: listed per package in PLAN step 7.

EVIDENCE:
- Read: `docs/ai/current-task.md` and the headings of `decisions.md`; `routes/{web,api}.php`; `bootstrap/app.php`; `AppServiceProvider`; `EnsureVerifiedMember`; `HostTermsService`; the acceptances migration; `config/legal.php`, `cors.php`, `app.php`; `AdminAccessSeeder`; `AdminAuditService`; `MemberNotificationService`; `ApiActionToast`; registration request and service; the auth controllers; `CoinPackage` admin controller and page; `AdminLayout`.
- Website: `main.tsx`, `customerApi.ts`, stores, `TermsOfServicePage`, the shapes of the 4 content JSON files, the component map of `App.tsx`, CSS fonts.
- App: `pubspec`, `main.dart`, `app_locales.dart`, `customer_api.dart`, `session_controller.dart`.
- Checked: Flutter SDK Material language list; Node `Intl.PluralRules` / `DisplayNames` for the 23 codes; PHP 8.4 with ext-intl locally (not relied on); Laravel vendor (`SetCacheHeaders`, `Translator::setLoaded`, `withCommands`).

RISKS:
- **Level 3:** migrations, a new public API, admin permissions, a registration change, and legal consent.
- **Data and compatibility:**
  - All schema changes only add things.
  - No backfill: a user with no preference row means English.
  - API `code`s and response shapes stay the same; only `message` text gets localized.
  - English output must match today's text byte for byte, so existing suites pass unchanged.
- **Legal / consent:**
  - Host Terms text, the consent wording, and every translated legal, financial or consent string need human legal and native review before production.
  - Non-English versions never become binding unless the owner and counsel decide so.
  - A change to English Host Terms needs a code release that updates the catalogue and `config/legal.php` version + sha256 together.
- **Translation quality:** AI drafts for Sanskrit, Bodo, Dogri, Maithili, Kashmiri, Manipuri and Santali are high risk. Native review is mandatory, and none may be published by the seeder.
- **Layout:** Indic strings run 30–60% longer and Nastaliq needs more line height. RTL needs CSS work. English pixel parity is the gate; other languages need ui-verifier sign-off.
- **Queue workers** keep loaded translations in memory. Fix by calling `translator->setLoaded([])` in `Queue::before`.
- **Shared IPs:** carrier-grade NAT in India means many users share one IP. Public limits must be generous (below).
- **Owner decisions (I have not invented these):**
  1. **Binding language.** English legally binding, with a "translation for convenience" notice on translated legal pages — counsel to confirm.
  2. **SMS language.** Localized SMS in India needs DLT template registration per language, and non-Latin SMS costs more (UCS-2, 70 characters per segment). The OTP SMS stays English, with a config switch `localization.localized_sms=false`.
  3. **Activation threshold.** Current rule: a language can be activated once it has at least one published version. Is a minimum completion % required?
  4. **Default roles for the new permissions.** Proposed: Super Admin only.
  5. **Digits.** Latin digits and Indian (en-IN) grouping for all money, coins, counts and OTPs in every language. Recommended to keep the financial display unchanged.
  6. **Scripts.**
     - Manipuri in Bengali script (`mni-Beng`) as given, or Meitei Mayek (`mni-Mtei`, the increasingly official script, which needs fonts)?
     - Sindhi in Arabic or Devanagari script?
     - Konkani in Devanagari?
  7. **Plural forms for sa/mai/mni.** Only the `other` form, since CLDR has no data.
  8. **Fonts.**
     - Ol Chiki is missing on iOS/macOS.
     - Nastaliq: on Android, Urdu and Kashmiri fall back to Naskh.
     - Possible files: Noto Sans Ol Chiki (~50 KB, OFL), optionally Noto Nastaliq Urdu (~0.5 MB). Flagged, not added.
  9. **Admin-written content stays untranslated:** notification campaigns and templates, host plan names, coin package names, spotlight policy text.
  10. **SEO.** No per-locale URLs (`/ml/...`); crawlers see English.
  11. **Separation of duties.** Should one admin be allowed to both edit and approve the same string?
  12. **Older app builds.** `preferred_locale` is optional on the app endpoint until a minimum app version is enforced.
  13. **Five extra modules** beyond the given list: `discovery`, `safety`, `spotlight`, `host_plans` (plus help covering Contact us).

RECOMMENDATION:

**DESIGN 1 — Schema** (for db-architect review). Every migration is additive and works on both SQLite and MySQL; JSON columns are stored as text on SQLite. Migration order:

1. **`2026_11_25_000001_create_languages_table`**
   - Columns: `id`; `code varchar(20) unique` (canonical BCP-47); `name varchar(80)`; `native_name varchar(80)`; `direction varchar(3)` (ltr/rtl); `plural_rule varchar(32)`; `display_order smallint unsigned`; `is_active bool default 0`; `is_fallback bool default 0`; `published_version int unsigned default 0`; `published_at null`; `completion_percent decimal(5,2) default 0` (published completion); timestamps.
   - Index: `(is_active, display_order)`.
   - Inserts the `en` row (active, fallback), so the app works before any seeding.
2. **`…000002_create_translation_groups_table`** (the "modules")
   - Columns: `slug varchar(40) unique`, `name`, `description null`, `clients json` (web/app/server), `review_level varchar(16)` (standard/sensitive), `display_order`, timestamps.
3. **`…000003_create_translation_keys_table`**
   - Columns: `translation_group_id FK restrict`; `key varchar(191) unique`; `note varchar(500) null`; `clients json null` (overrides the group); `is_plural bool`; `placeholders json` (taken from English); `max_length smallint null`; `review_level null` (override); `document varchar(40) null`; `deprecated_at null`; timestamps.
   - Index: `(translation_group_id, deprecated_at)`.
4. **`…000004_create_translation_values_tables`**
   - `translation_values`:
     - Links and content: `translation_key_id FK cascade`, `language_id FK cascade`, `value text null`, `plural_forms json null`.
     - Workflow: `status varchar(12)` (draft/in_review/approved), `origin varchar(16)` (catalogue/seed/ai_draft/import/admin), `review_note null`, `updated_by_admin_id FK null nullOnDelete`, `reviewed_by_admin_id FK null nullOnDelete`, `reviewed_at null`.
     - Tracking: `value_hash char(64)`, `source_hash char(64) null` (hash of the English text it translates), `seed_hash char(64) null`, `revision int unsigned default 1` (optimistic lock).
     - Timestamps. Unique `(translation_key_id, language_id)`; index `(language_id, status)`.
   - `translation_value_revisions`: `translation_value_id FK cascade`, `admin_user_id null nullOnDelete`, `action varchar(20)`, `before json`, `after json`, `created_at`. Index `(translation_value_id, id)`.
5. **`…000005_create_translation_versions_tables`**
   - `translation_versions` (cannot be changed or deleted, like `AdminAuditLog`): `language_id FK restrict`, `version int unsigned`, `action varchar(12)` (publish/rollback/sync), `restored_from_version null`, `groups_changed json`, `key_count`, `completion_percent`, `bundle_hash char(64)`, `source_version int unsigned` (English version at publish), `published_by_admin_id null nullOnDelete`, `reason varchar(500) null`, `published_at`, `created_at`. Unique `(language_id, version)`.
   - `translation_version_groups`: `translation_version_id FK restrict`, `translation_group_id FK restrict`, `payload longText` (JSON: key → string or plural object), `payload_hash`, `source_hash null` (hash of the English group payload at publish), `key_count`. Unique `(translation_version_id, translation_group_id)`.
6. **`…000006_create_user_language_preferences_table`**
   - Columns: `user_id FK cascade unique`, `language_id FK restrict` (so a language that users prefer cannot be deleted), `source varchar(16)` (registration/settings/admin), `client varchar(10) null`, timestamps. Index `(language_id)`.
   - No backfill: no row means English.
7. **`…000007_add_locale_to_user_agreement_acceptances`**
   - Adds nullable `locale varchar(20)` and nullable `translation_version int unsigned`.
   - `down()` refuses to run if any value is non-null (evidence, same pattern as the existing table).
8. **`…000008_add_i18n_to_user_notifications`**: adds nullable `i18n json` holding `{t: titleKey, m: messageKey, p: params}`.
9. **`…000009_add_localization_admin_permissions`**: inserts the 6 permissions below and grants them to `super-admin`.

Expected size: about 4.5k keys × 23 languages ≈ 100k value rows. Each version stores one JSON block per module (about 25 rows per publish).

**DESIGN 2 — Backend**

*Enums* (`app/Enums/Localization/`): `TextDirection`, `PluralRule` (`one_i1_v0`, `one_n1`, `one_i0_or_n1`, `one_n0_to_1`, `one_n1_two_n2`, `other`; each with `categories()` and `select(n,i,v)`), `TranslationStatus`, `TranslationOrigin`, `ReviewLevel`, `TranslationClient`, `PublicationAction`, `LanguagePreferenceSource`.

*Models:* `Language`, `TranslationGroup`, `TranslationKey`, `TranslationValue`, `TranslationValueRevision`, `TranslationVersion` (immutable), `TranslationVersionGroup` (immutable), `UserLanguagePreference`. `User` gets `languagePreference()` (hasOne) and implements `HasLocalePreference`.

*Languages, codes and plural rules* (seeded from `resources/i18n/languages.json`):

| Code | Plural rule | Direction | Flutter Material strings |
|---|---|---|---|
| `en` (active, fallback) | `one_i1_v0` | ltr | yes |
| `ml` | `one_n1` | ltr | yes |
| `hi` | `one_i0_or_n1` | ltr | yes |
| `ta` | `one_n1` | ltr | yes |
| `kn` | `one_i0_or_n1` | ltr | yes |
| `te` | `one_n1` | ltr | yes |
| `bn` | `one_i0_or_n1` | ltr | yes |
| `mr` | `one_n1` | ltr | yes |
| `gu` | `one_i0_or_n1` | ltr | yes |
| `pa-Guru` | `one_n0_to_1` | ltr | yes |
| `or` | `one_n1` | ltr | yes |
| `as` | `one_i0_or_n1` | ltr | yes |
| `ur` | `one_i1_v0` | rtl | yes |
| `kok` | `one_i0_or_n1` | ltr | no |
| `sa` | `other` | ltr | no |
| `ne` | `one_n1` | ltr | yes |
| `sd-Arab` | `one_n1` | rtl | no |
| `mai` | `other` | ltr | no |
| `doi` | `one_i0_or_n1` | ltr | no |
| `ks-Arab` | `one_n1` | rtl | no |
| `mni-Beng` | `other` | ltr | no |
| `brx` | `one_n1` | ltr | no |
| `sat-Olck` | `one_n1_two_n2` | ltr | no |

- All except `en` start inactive, in the order above, with the native names exactly as given (flag `बर'` for an apostrophe check).
- **Flutter:** `Locale.fromSubtags(languageCode: first subtag, scriptCode: script subtag)`.
- **Web:** use the code as-is in `Intl`, adding `-u-nu-latn`, with `en-IN` as fallback.
- **Plurals on all three platforms** use our shared rule table (the `plural_rule` from the API), not `Intl.PluralRules`. A web test checks our table against Intl for every locale Intl supports.

*Message format:*
- Placeholders are `{name}`.
- Plural keys store an object of CLDR categories and select on the `{count}` parameter. `other` is always required, plus each category of the language's rule.
- Non-`other` forms may leave out `{count}`; every other placeholder is required in every form.
- No literal braces, no HTML, no nested selects.
- A parameter may itself be `{"t":"key"}`, which is translated.
- Money parameters carry the fully formatted string (`₹500.00`).

*Services* (`app/Services/Localization/`):
- `PluralRules` and `MessageFormatter`.
- `Catalogue`: reads `resources/i18n/{languages,groups}.json`, `catalogue/en/**/*.json` and `documents/*.json`.
- `TranslationValidator`, which returns a `ValidationReport` with errors and warnings per key:
  - **Errors:**
    - a required approved value is missing;
    - the placeholder set differs from English;
    - plural categories are not exactly the language's set;
    - syntax or HTML problems;
    - `max_length` is exceeded;
    - `LUVZY`/`Luvzy`, `₹`/`INR` or a digit sequence that appears in English is missing;
    - a key is a prefix of another key (needed so Laravel can rebuild nested arrays);
    - in sensitive groups: the value is stale (`source_hash` differs from current English) or the reviewer lacks `translations.legal.review`.
  - **Warnings:** a stale value in a standard group; whitespace differences.
- `TranslationRepository`: published lines per locale and group, with cache, falling back to the English catalogue file.
- `BundleBuilder`: target text where that group is published, otherwise published English. For sensitive groups whose English changed since that language's publish, it serves English for the whole group.
- `TranslationPublisher`:
  - publish(language, groups, reason, actor) and rollback(language, version, reason, actor);
  - runs in a transaction with a lock on the language row;
  - calls `PublishGuard` implementations listed in `config/localization.php` (`publish_guards`);
  - updates `languages.published_version`, `published_at` and `completion_percent`;
  - clears the cache after commit.
- `LocalizationCache`: keys `i18n:versions` and `i18n:bundle:{code}:{revision}:{client}`. A new version means a new key; publish, activate, deactivate and reorder forget `i18n:versions`.
- `CatalogueSync`, `DraftImporter`, `TranslationFileReader` / `TranslationFileWriter`, `LocaleResolver`, `CompletionCalculator`.

*Commands* (found automatically):
- `i18n:sync [--publish-en] [--dry-run]`
  - Upserts languages (insert only; admin edits are never overwritten), groups and keys; keys removed from the catalogue get `deprecated_at` and are never deleted.
  - Updates English values only while the stored hash equals `seed_hash`, i.e. the value is untouched by an admin.
  - With `--publish-en`, English changes are published as a `sync` version, subject to the guards. Running it twice changes nothing and makes no new version.
- `i18n:import-drafts [--locale]`: imports as draft with origin `ai_draft`. Skips values that are `in_review` or `approved`, or whose `value_hash` differs from `seed_hash`.
- `i18n:validate [--locale|--path]`: for translators and CI.
- `i18n:export --locale [--groups] [--missing-only] [--format=translations|catalogue] --out`.

*Seeders:* `LanguageSeeder`, `TranslationCatalogueSeeder` (= sync with English published as v1) and `TranslationDraftSeeder`, called from `DatabaseSeeder`. Non-English languages are never published by seeding.

*Request locale:*
- `ResolveRequestLocale` is appended to the api group. Order: a valid, active `X-Luvzy-Locale` header (or `?locale=` on public GETs), then the preference of `auth('sanctum')->user()` if that language is active, then `en`.
- It sets `App::setLocale` and the `Content-Language` header.
- `Accept-Language` is deliberately ignored: browsers send it implicitly and it would override the saved preference.
- The admin web group stays `en`.

*Server text:*
- `DatabaseTranslationLoader` wraps Laravel's `FileLoader` and is registered with `$app->extend('translation.loader')` in `AppServiceProvider::register`.
  - For namespace `*` and a known group it returns published lines, nested with `Arr::undot`, with `{x}` turned into `:x` and plural keys left out.
  - Anything else goes to `FileLoader`.
- Laravel's English fallback locale then fills gaps from published `en`, and then from the catalogue file. So tests on an empty SQLite database still get English.
- `validation.*` copies Laravel's English messages with `{attribute}` placeholders, plus `validation.attributes.*`.
- Plurals use `Messages::choice($key, $count, $params, ?$locale)`.
- Queue workers: `Queue::before(fn () => app('translator')->setLoaded([]))`.

*Recipient language:*
- `LocaleResolver::forUser(User|int)` (one query, memoized per request or job).
- Mail and notifications pick it up automatically through `HasLocalePreference`.
- `MemberNotificationService::notifyKey($recipient, $titleKey, $messageKey, $params, $type, …)`:
  - stores English in `title`/`message` (admin views and old clients keep working) plus `i18n`;
  - `UserNotificationController::payload` re-renders `i18n` rows in the request locale, so a language switch also changes old notifications;
  - older rows and admin campaigns are shown unchanged.
- `GirlOnlineAlerts`: no change needed, because text is rendered at read time.
- `ApiActionToast` uses `__()` in the request locale.
- SMS: `TwilioSmsOtpSender::send($phone, $code, ?$locale)` uses key `sms.otp.sign_in`, English unless `localization.localized_sms` is on.
- There is no push provider today; the `push` group is reserved.
- Broadcast events carry topics only, so no change.

*Codes added (additive) so clients stop matching on text:* `account_inactive` (`EnsureActiveMember`), `stories_age_restricted` (`StoryAccessService`).

*Routes:*
- `routes/api.php` adds `require __DIR__.'/api_i18n.php';`.
- **Public routes:** no stateful/session middleware (`withoutMiddleware(EnsureFrontendRequestsAreStateful::class)`) and `cache.headers:public;max_age=300;etag`.
  - **Rate limits:** `i18n-meta` 300 per minute per IP for `GET /api/v1/i18n/languages` and `/versions`; `i18n-bundle` 120 per minute per IP for bundles and documents.
- **Bundle caching:** `?revision=` equal to the current revision → `public, max-age=31536000, immutable`; a different revision → `no-cache` and the current bundle.
- **Public endpoints and names:**
  - `GET /api/v1/i18n/languages` — `api.i18n.languages`
  - `GET /api/v1/i18n/versions` — `api.i18n.versions`
  - `GET /api/v1/i18n/bundles/{locale}?client=web|app&revision=` — `api.i18n.bundle`
  - `GET /api/v1/i18n/documents/{document}?locale=` — `api.i18n.document`; documents are `terms-of-service | privacy-policy | community-guidelines | faq`.
- **Member endpoints:** `GET` and `PUT /api/v1/account/language` (`api.account.language.show` / `.update`) inside the existing `account` group, with `throttle:10,1,locale-update` on PUT. Both names are added to `EnsureVerifiedMember::ALLOWED_ROUTES`.
- `config/cors.php` exposes `ETag` and `Content-Language`.

*Response shapes* (public responses contain no timestamps, so ETags are stable):
- **Languages:**
  ```json
  {"data":[{"code":"ml","name":"Malayalam","native_name":"മലയാളം","direction":"ltr","display_order":2,"is_fallback":false,"revision":"4.9","plural_rule":"one_n1","plural_categories":["one","other"]}],"meta":{"fallback_locale":"en"}}
  ```
- **Versions:** `{"data":{"fallback_locale":"en","languages":{"en":"9.9","ml":"4.9"}}}`. A revision is `{language version}.{English version}`.
- **Bundle:**
  ```json
  {"data":{"locale":"ml","revision":"4.9","direction":"ltr","plural_rule":"one_n1","groups":{"common":"ml","legal":"en"},"messages":{"common.actions.save":"…","wallet.balance.coins":{"one":"…","other":"…"}}}}
  ```
  - Unknown or inactive locale: `404 {"message":"…","code":"locale_not_available"}`.
- **Document:** `{"data":{…same shape as today's content JSON…},"meta":{"document":"terms-of-service","locale":"en","requested_locale":"ml","is_fallback":true,"binding_locale":"en","revision":"4.9","host_terms":{"version":"2026-11-24","sha256":"590e…"}}}`
- **Preference:** `{"data":{"preferred_locale":"ml","effective_locale":"ml","source":"settings","updated_at":"…"}}`. PUT with an inactive code returns 422 `errors.locale`. PUT fires `MemberPageUpdated($id, ['account'])` so the other device applies it live.
- **`/auth/me` and the other two payload builders** add `preferred_locale` (default `en`), `effective_locale` and `locale_source` (`default|registration|settings`).

*Registration:*
- `preferred_locale` is `required|active code` on the website endpoint, and `sometimes` on the app and legacy endpoints (falling back to the request locale, then `en`).
- `CustomerRegistrationService` creates the preference row inside the same transaction.

*Legal documents and Host Terms:*
- **Where the text lives:**
  - Structure files: `resources/i18n/documents/{doc}.json`. These are today's JSON files with every text leaf replaced by `{"$t":"legal.terms.host_terms.sub01.p01"}`; ids, icons and booleans stay as literals.
  - English text: `catalogue/en/documents/{doc}.json`.
  - `hostTermsVersion` and `hostTermsSha256` are injected from config.
- **`LegalDocumentService::render(doc, locale)`:**
  - Uses the whole `legal` (or `help.faq`) group from one source: the target language if published and not stale, otherwise English.
  - Rendering English must deep-equal today's website JSON. Fixtures copied into `tests/Fixtures/legal/`.
  - The host-terms section must satisfy `hash('sha256', json_encode($section, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_LINE_TERMINATORS)) === config('legal.host_terms.sha256')`.
- **`HostTermsPublishGuard`** blocks any English publish, sync or rollback whose rendered host-terms hash differs from config (`host_terms_hash_mismatch`: bump `legal.host_terms` in a release first).
- **`HostTermsService::accept`:**
  - additionally refuses with 409 `host_terms_unavailable` if the currently published English hash is not the config hash (defense in depth);
  - records `locale` and `translation_version` (optional, validated in `AcceptHostTermsRequest`);
  - is otherwise unchanged (same unique key, idempotent).
- A translated Host Terms page shows a "the English version is binding" notice with a link to the English version. What the host saw can be reproduced from the unchangeable `translation_version_groups` row plus the structure file in git.

*Permissions* (module `localization`):
- `languages.view`: view and export
- `languages.manage`: create, edit, activate, reorder, delete languages
- `translations.edit`: edit, bulk edit, import, submit for review
- `translations.review`: approve or reject standard groups
- `translations.legal.review`: approve or reject sensitive groups and keys
- `translations.publish`: publish and roll back

Default: Super Admin only (owner decision 4).
- Sensitive groups: `legal`, `payments`, `wallet`, `earnings`, `withdrawals`, `host_verification`, `host_plans`. Consent and financial keys elsewhere are marked sensitive at key level.
- A reason is required (`AdminReasonDialog`) for publish, rollback, deactivate and delete.
- Audit actions: `language.created|updated|activated|deactivated|reordered|deleted`, `translation.updated|bulk_updated|status_changed|imported|exported|published|rolled_back`. Bulk audit entries store counts only; per-string history goes to the revisions table.

*Admin routes* (`routes/web.php`; `{language}` uses `whereNumber`):

| Method | Path | Name | Permission | Extra |
|---|---|---|---|---|
| GET | `/admin/languages` | `admin.languages.index` | view | |
| POST | `/admin/languages` | `.store` | manage | |
| PATCH | `/admin/languages/order` | `.order` | manage | |
| GET | `/admin/languages/{language}` | `.show` | view | |
| PATCH | `/admin/languages/{language}` | `.update` | manage | |
| PATCH | `/admin/languages/{language}/status` | `.status` | manage | |
| DELETE | `/admin/languages/{language}` | `.destroy` | manage | |
| GET | `/admin/translations?language=&group=&status=&search=` | `admin.translations.index` | view | |
| PATCH | `/admin/languages/{language}/translations/{key}` | `admin.translations.update` | edit | |
| PATCH | `/admin/languages/{language}/translations` | `.bulk` | edit | ≤200 rows, all or nothing |
| POST | `/admin/languages/{language}/translations/transitions` | `.transition` | edit or review by action | |
| GET | `/admin/languages/{language}/translations/export` | `.export` | view | throttle 10/min |
| POST | `/admin/languages/{language}/translations/import` | `.import` | edit | throttle 10/min |
| POST | `/admin/languages/{language}/publish` | `admin.translations.publish` | publish | throttle 10/min |
| GET | `/admin/languages/{language}/versions/{version}` | `.versions.show` | view | diff |
| POST | `/admin/languages/{language}/versions/{version}/rollback` | `.rollback` | publish | |
| GET | `/admin/languages/{language}/preview` | `.preview` | view | |

Rules:
- English cannot be deactivated, deleted or have its code changed.
- Language codes never change after creation.
- Delete is allowed only for an inactive language that was never published and has no preferences.
- Activation requires `published_version ≥ 1`.
- Translation edits send `revision` and get 409 if someone else changed the value.

*Import/export file format* (`luvzy-translations/1`; the drafts directory uses the same format):
```json
{"format":"luvzy-translations/1","locale":"ml","source_locale":"en","source_version":9,"origin":"ai_draft","entries":[{"key":"auth.login.title","source":"Sign in to LUVZY","value":"…","note":""},{"key":"wallet.balance.coins","source":{"one":"{count} coin","other":"{count} coins"},"value":{"one":"…","other":"…"}}]}
```
- **Limits:** up to 5 MB, 10,000 entries, JSON depth 6, values up to 10,000 characters, valid UTF-8 normalized to NFC, no control characters except `\n`.
- **Handling:** unknown keys are rejected; a `source` that differs from current English imports the entry but marks it stale; invalid entries are rejected one by one.
- **Status:** imports set `draft` or `in_review` only. Approved values are overwritten only with `overwrite_approved` and review permission, and even then a new draft is created.
- **Result:** `{created, updated, unchanged, skipped_protected, stale, rejected:[{key,reason}]}`.

**DESIGN 3 — Admin module** (stays English)
- New nav item "Languages & Translations" (lucide `Languages` icon) under Administration, permission `languages.view`.
- `pages/Admin/Localization/Languages/Index.tsx`:
  - Summary cards: active of total, average published completion, awaiting review, last publish.
  - Filters: search on name, native name or code; status; direction.
  - Table with drag reorder (`CoinPackages` pattern): native name rendered with `lang`/`dir`, code, direction, active switch with confirm, published and working completion bars, version, updated date, and actions.
  - Add/edit dialog.
- `Languages/Show.tsx`:
  - Per-group table: keys, approved, in review, draft, missing, invalid, stale, published / fallback / outdated.
  - Publish dialog: choose the groups that are ready; blocking errors link to the rows; reason required.
  - Version history with diff and rollback; import/export buttons.
- `Translations/Index.tsx`:
  - Filters: language (required), group, status (including missing, stale, invalid), search across key, English and value, origin `ai_draft`.
  - Rows: key and note, English source, an editor textarea with the language's `dir`/`lang`, a plural editor showing that language's categories, placeholder chips and inline errors.
  - Row actions: save, submit, approve, reject with note, revert to published, history drawer.
  - Bulk bar for multi-select, and bulk edit.
  - 50 rows per page.
- `Translations/Preview.tsx`: English beside the target in draft or published form, RTL applied, plural samples for 0/1/2/5/21, sample parameter values. Live draft preview on the website is out of scope.
- Shared components in `resources/js/components/admin/localization/`. Reuse `AdminLayout`, `AdminTableStatus`, `AdminTablePagination`, `AdminConfirmDialog`, `AdminReasonDialog`, `FlashToast`, and `LikeSearch` for escaping.

**DESIGN 4 — Website**
- **`src/i18n/` (zustand `useI18nStore`, no provider needed, so existing tests work):**
  - `useT()` returns a reactive `t(key: MessageKey, params?)`. Plural selection is automatic from `params.count`. If a key is missing in the current language it uses English; if missing everywhere it returns the key and warns in development.
  - `translate()` is the non-React version (`getState`).
  - `<Trans k params={{ terms: <Link/> }}/>` for links inside text.
  - `useLocale()` returns `{ locale, direction, languages, status, setLocale }`.
  - `format.ts`: `formatNumber` / `formatInr` (en-IN, Latin digits); `formatDate(d, style)` uses `Intl.DateTimeFormat([locale+'-u-nu-latn','en-IN'])`.
  - Generated `MessageKey` union in `generated/keys.ts`, so `tsc` catches mistyped keys.
- **Startup (`main.tsx`):**
  - `initI18n()` runs synchronously before render. It reads localStorage `luvzy.i18n.locale`, `luvzy.i18n.bundle.v1.<code>` (`{format, revision, client, direction, plural_rule, messages}`) and `luvzy.i18n.languages.v1`, checks their shape, sets `<html lang dir>`, then renders.
  - `startI18nSync()` runs from `main.tsx`, never inside `App`, so tests see no extra fetches. It calls `/i18n/languages` and `/i18n/versions` (`credentials:'omit'`; browser HTTP cache plus ETag). If the revision changed it fetches the bundle with `?revision=` and applies it. If the current locale is no longer active it switches to `en` with a toast.
  - It re-checks on `visibilitychange`, at most every 10 minutes.
  - Storage keeps only the current and previous bundles; all access is wrapped in try/catch.
- **`customerApi.request()`** sends `X-Luvzy-Locale` on every request, and adds `Customer.preferred_locale/effective_locale`, a `register(...preferred_locale)` parameter, `accountLanguage()` / `updateAccountLanguage()`, and `acceptHostTerms(...locale, translation_version)`.
- **After `me()` / login:** apply the server preference if it differs and is active. Sign-out keeps the device language. An `account` realtime topic triggers a `me()` refetch, which applies a language changed on another device.
- **Language switching:** the selector fetches the bundle first and keeps the current language until it arrives. Then it swaps instantly, persists the choice, and PUTs it if signed in (optimistic, reverted with a toast on failure). Offline, it shows an error and stays.
- **`LanguageSelector`:** a searchable dialog with a listbox, keyboard support, and each native name wrapped in `<span lang>`. Placements:
  - Landing header, for guests (trigger shows the current native name);
  - the AuthPage register field "App language", preselected from the current UI language;
  - Settings → General → "App language".
- **Legal and FAQ pages:** `useLegalDocument(doc)` fetches the document endpoint and renders it with the existing components, which keep the same JSON shape. Pages show a loading skeleton, an error with retry, a notice when shown in English as fallback, and a binding notice plus "View English" when translated. The 4 `*-content.json` files are then deleted.
- **SEO:** `document.title` and the meta description come from keys; `<html lang>` updates; no locale in URLs.
- **English fallback:** `scripts/i18n/sync-fallback.mjs` projects the backend catalogue (keys whose clients include `web`, excluding document keys) into `src/i18n/generated/en.json` and `keys.ts`. These are committed, carry a `_generated` meta header, and are never edited by hand. Drift tests: vitest (if the sibling repo is present) and PHPUnit. A source scan test checks that every literal `t('…')` key exists. The fallback holds all English web keys, which is the minimum that guarantees no raw keys offline; legal documents are not included.
- **Migrating `App.tsx`:** component by component. Add `const t = useT()` and pass `t` into helper functions (`callStatusView`, `directoryHeading`, …). The English text must stay identical. Replace the text-matching logic at `App.tsx:349` and `:1511` with `code` checks.
- **RTL and script CSS:**
  - Set `dir` on `<html>`.
  - Make critical layouts use logical properties under `[dir=rtl]`.
  - For non-Latin scripts: `:lang(…)` resets `letter-spacing` to normal (and to 0 for Arabic scripts) and adds line height (about 1.9 for Nastaliq).
  - English CSS is untouched.

**DESIGN 5 — Flutter**
- **`lib/core/localization/`:**
  - `l10n.dart`: an immutable `L10n` with `t(key, [params])`, `spans(key, {name: InlineSpan})`, `locale`, `direction`, `flutterLocale`.
  - `plural_rules.dart`, `message_format.dart`.
  - `l10n_cache.dart` (shared_preferences): `luvzy.i18n.locale`, `luvzy.i18n.bundle.v1.<code>` (JSON including etag and revision), `luvzy.i18n.languages.v1`. No `path_provider`.
  - `l10n_repository.dart` (API calls).
  - `l10n_controller.dart`: a riverpod `Notifier`; plus the static `AppL10n.current` for non-widget code such as `CustomerApiException` messages.
  - `l10n_scope.dart`: InheritedWidget with `context.l10n`. Without a scope it falls back to bundled English, so existing widget tests keep working.
  - `app_localizations_delegates.dart`:
    - Material and Cupertino delegates use the Global delegates for the 14 supported languages, otherwise English.
    - The Widgets delegate returns the direction from our language data (rtl for `ur`, `sd-Arab`, `ks-Arab`).
  - `language_selector.dart`.
  - `generated/fallback_en.g.dart`, produced by `tool/i18n/sync_fallback.dart --modules=`.
- **Startup:**
  - `main()`: `ensureInitialized` → `SharedPreferences.getInstance()` → restore the cached locale and bundle → `runApp(ProviderScope(overrides: [initial l10n state]))`, so the first frame is already in the right language.
  - Then, from `main()` and not from widgets, start the sync (versions; If-None-Match; 304), then the existing session bootstrap. Its `/app/auth/me` applies `preferred_locale`.
  - On `AppLifecycleState.resumed`, re-check at most every 10 minutes.
  - Offline: cached bundle or English.
- **`MaterialApp.router`:** `locale`, `supportedLocales` (active languages plus `en`), the three delegates, and the existing builder wrapped in `L10nScope`.
- **`customer_api.dart`:** `X-Luvzy-Locale` header, `ApiResponse.headers` (optional, default empty, so test fakes keep compiling), raw GET with headers for i18n calls, `accountLanguage` / `updateAccountLanguage`, `register(preferred_locale)`, and codes on exceptions.
- **`pubspec.yaml`:** add `flutter_localizations: sdk: flutter` (from the SDK, pins `intl`; no direct `intl`). No other dependencies.
- **Selector placements:** the welcome/login screen (top-right chip), a registration field, and a Settings row.
- **Dates:** `MaterialLocalizations` formatters. Money stays manual with Latin digits.
- **Layout:** use `EdgeInsetsDirectional` / `AlignmentDirectional` where layouts would mirror incorrectly.

**DESIGN 6 — Key inventory**
- **Naming:** `<group>.<screen>.<element>[.<variant>]`, lowercase `snake_case`, 2–6 segments, at most 191 characters. The first segment must be a group, and no key may be a prefix of another.
  - Errors: `errors.<area>.<code>`, matching the API `code` where one exists.
  - Toasts: `<group>.toast.<action>.title|message`.
  - Notifications: `notifications.<type>.title|message`.
  - Validation keys follow Laravel's names.
  - Documents: `legal.terms.<section>.{title,p01,b01,sub01.*,table.h1,table.r1c1}` and `help.faq.*`.
- **Groups (28):** the given 24 (`favourites`, `host_verification`, `help` = help and support) plus `discovery`, `safety`, `spotlight`, `host_plans`.
- **Catalogue files**, split into one file per group to avoid merge conflicts; together they form one logical catalogue:
  - `resources/i18n/catalogue/en/<group>.json`: `{"format":"luvzy-catalogue/1","keys":{"chat.composer.placeholder":{"value":"Type a message","clients":["web","app"],"note":"…"}}}`
  - plus `catalogue/en/documents/*.json` and staging files `catalogue/en/_staging/<package>.json`.
  - Any duplicate key across files fails a test.
  - These files live under `resources/` rather than `database/seeders/data/` because the loader reads them at runtime.
- **Shared text:** website and app use the same key when the meaning is the same, listing both clients. Platform-specific wording gets a `.web` / `.app` suffix.
- **Extraction (one-off tools, committed for repeatability):**
  - `luvzy-website/scripts/i18n/extract-strings.mjs` (TypeScript compiler API, already a dev dependency): JSX text, aria-label/title/placeholder/alt, and literals passed to `setError` / `showToast`.
  - `luvzy-app/tool/i18n/extract_strings.dart`: token/regex scan, no new dependencies.
  - `luvzy-backend/tools/i18n/extract_backend.php` (nikic/php-parser from vendor): member-facing `message`, `withMessages`, `abort`, `notify`, toasts, SMS.
  - Output: `luvzy-backend/artifacts/i18n/inventory.{web,app,server}.json`, which a human merges into the catalogue, plus `key-map.{web,app,server}.json` (file:line → key) that the migration developers follow.
  - Admin-only strings are excluded.

**PLAN** (step 7: work packages; writers never share a file; files are listed per package)

1. **B1a Localization core** — backend-laravel A — depends on nothing — can run in parallel with C1.
   - Creates:
     - migrations 000001–000006 and 000009;
     - `app/Enums/Localization/*`;
     - the 8 models;
     - `app/Services/Localization/*` (core list above, including the `PublishGuard` interface);
     - `config/localization.php`;
     - `resources/i18n/{languages,groups}.json`;
     - `app/Console/Commands/I18n{Sync,ImportDrafts,Validate,Export}.php`;
     - `database/seeders/{LanguageSeeder,TranslationCatalogueSeeder,TranslationDraftSeeder}.php`;
     - `tests/Unit/Localization/*`, `tests/Feature/Localization/{Catalogue,Publisher,Validator,Seeder}Test.php`;
     - `tests/Fixtures/i18n/*`.
   - Edits: `DatabaseSeeder.php`, `AdminAccessSeeder.php`.
2. **C1 Catalogue and inventory** — implementer (catalogue owner) — needs the format from this plan; runs `i18n:validate` once B1a is done — parallel with B1a.
   - Creates the three extract tools, `resources/i18n/catalogue/en/<group>.json` for every non-document group, `artifacts/i18n/*`.
   - No source-code edits.
3. **B1b APIs, locale, preferences, registration** — backend-laravel A — after B1a — not parallel with B3 or B4 (they need it); parallel with B2.
   - Files:
     - `routes/api.php`, new `routes/api_i18n.php`;
     - `app/Http/Controllers/Api/I18n/{Language,Version,Bundle}Controller.php`, `Api/AccountLanguageController.php`;
     - `app/Http/Requests/Api/I18n/BundleRequest.php`, `Api/Account/UpdateLanguageRequest.php`;
     - `app/Http/Middleware/ResolveRequestLocale.php`;
     - `app/Support/Localization/DatabaseTranslationLoader.php`;
     - `bootstrap/app.php` (middleware only), `config/cors.php`, `AppServiceProvider.php`;
     - `app/Models/User.php`, `EnsureVerifiedMember.php`;
     - the 3 `RegisterCustomerRequest` files, `CustomerRegistrationService.php`, the 3 auth controllers;
     - `tests/Feature/Localization/{PublicI18nApi,LanguagePreference,RegistrationLocale,RequestLocale}Test.php`.
4. **B2 Admin module** — backend-laravel B — after B1a — parallel with B1b, B3, B4.
   - Files: `routes/web.php`, `app/Http/Controllers/Admin/Localization/*`, `app/Http/Requests/Admin/Localization/*`, `app/Services/Localization/Admin/*` (new files only; B1a service changes go through the lead), `resources/js/pages/Admin/Localization/**`, `resources/js/components/admin/localization/*`, `AdminLayout.tsx`, `resources/js/types/admin.ts`, `tests/Feature/Admin/Localization/*`.
   - Only B2 runs the admin `npm run build`, and only after the other backend writers are idle.
5. **B3 Legal documents and Host Terms** — backend-laravel A — after B1b — parallel with B2 and B4.
   - Files:
     - `resources/i18n/documents/*.json`, `resources/i18n/catalogue/en/documents/*.json`, `tests/Fixtures/legal/*.original.json`;
     - `app/Services/Localization/LegalDocumentService.php`, `app/Services/Legal/HostTermsPublishGuard.php`;
     - `Api/I18n/DocumentController.php` plus its route line in `routes/api_i18n.php`;
     - `config/legal.php` (references only, never version or hash), `config/localization.php` (guard registration);
     - `HostTermsService.php`, `HostTermsController.php`, `AcceptHostTermsRequest.php`, `UserAgreementAcceptance.php`;
     - migration 000007;
     - `tests/Feature/HostTermsAcceptanceTest.php` (drift test now based on the rendered document), `tests/Feature/Localization/{LegalDocument,HostTermsLocalization}Test.php`.
6. **B4 Server messages** — backend-laravel C — after B1b and C1 — parallel with B2 and B3.
   - Files:
     - member-facing `app/Http/Controllers/Api/**` except HostTerms, I18n and AccountLanguage;
     - `app/Services/**` except Legal, Localization and Admin;
     - `app/Listeners/*`, `app/Jobs/*`, member `app/Http/Requests/Api/**` `messages()` (excluding Legal and Register*), `ApiActionToast.php`, `EnsureActiveMember.php`;
     - `bootstrap/app.php` (exception renderers; runs after B1b);
     - `UserNotificationController.php`, `MemberNotificationService.php`, `TwilioSmsOtpSender.php`;
     - migration 000008, `catalogue/en/_staging/server.json`;
     - `tests/Feature/Localization/{ServerMessages,NotificationLocalization}Test.php`.
7. **W1 Website runtime** — frontend-react A — after C1 (mocks the API to the shapes above).
   - Files: `src/i18n/**` (including `LanguageSelector.tsx` and its CSS), `src/i18n/generated/*`, `scripts/i18n/sync-fallback.mjs`, `package.json` (one script only), `src/services/customerApi.ts`, `src/main.tsx`, `tests/i18n/*`.
8. **W2 `App.tsx` migration** — frontend-react A — after W1 and B1b.
   - Files: `src/app/App.tsx`, `src/app/overrides.css` (selector styling only), `catalogue/en/_staging/web.json`.
   - The only writer of `src/i18n/generated/*` after W1.
9. **W3 Other pages and legal** — frontend-react B — after W1; legal pages after B3 — parallel with W2.
   - Files: `src/app/{ContactUs,DeleteAccount,FeaturedSpotlight,HelpFAQ,TermsOfService,PrivacyPolicy,CommunityGuidelines}Page.tsx`, `CallScreen.tsx`, new `useLegalDocument.ts`, `src/utils/validation.ts`, deletion of `src/app/*-content.json`, `tests/{hostTerms,hostTermsA11y,contactUs,validation}.test.tsx`.
   - Uses existing keys only; missing keys go to the lead or C2.
10. **F1 Flutter runtime** — flutter-dev A — after C1.
    - Files: `lib/core/localization/**`, `tool/i18n/*`, `lib/core/network/customer_api.dart`, `lib/main.dart`, `lib/features/session/session_controller.dart`, `pubspec.yaml`/`.lock`, `test/localization/*`.
11. **F2 Flutter group A** — flutter-dev A — after F1 and B1b.
    - Files: `features/auth/**`, `features/settings/**`, `features/profile/**`, `features/safety/**`, `lib/app/**`, `lib/core/{widgets,errors,utils}/**`, `catalogue/en/_staging/app.json`.
    - The only regenerator of the Flutter fallback.
12. **F3 Flutter group B** — flutter-dev B — after F1 — parallel with F2.
    - Files: `features/{discovery,stories,chat,calls,wallet}/**`.
    - Existing keys only.
13. **R RTL and script CSS** — frontend-react — after W2 and W3.
    - Files: `src/styles.css`, `src/app/*.css` (additive `:lang` / `[dir=rtl]` rules only).
14. **C2 Consolidation** — catalogue owner — after B4, W2, W3, F2, F3.
    - Folds `_staging/*` into the group files, regenerates both fallbacks, runs the drift tests, then exports English v1 for translators.
15. **T1–T6 Translation drafts** — translation producers — after C2 and B3 — parallel with each other.
    - Each writes only `database/seeders/data/translations/drafts/<locale>/*.json` and runs `i18n:validate`:
      - T1: ml ta kn te
      - T2: hi mr kok ne mai doi sa brx
      - T3: bn as mni-Beng or
      - T4: gu pa-Guru
      - T5: ur sd-Arab ks-Arab
      - T6: sat-Olck
    - Status `draft`, origin `ai_draft`. Order: common, auth, registration, errors, validation, settings, then the rest; legal last.
16. **QA:** tester, reviewer, security and second-opinion together; then ui-verifier; then judge. They start from the code-review-graph `detect_changes_tool`.

**ACCEPTANCE**
- **B1a:**
  - All 23 languages seeded in order with codes and rules as above; only `en` active.
  - Sync is idempotent (a second run makes no new version) and never overwrites admin-edited English.
  - Publishing is blocked for incomplete, invalid or stale-sensitive groups; versions increase monotonically; rollback creates a new version.
  - The guards are called.
- **C1:** every member-facing string in web, app and server is in the catalogue with its exact English text; no duplicates or prefix collisions; validation is clean; the key maps are complete.
- **B1b:**
  - Locale order is header → preference → en; invalid or inactive values are ignored.
  - ETag/304 works; public responses set no cookies; a draft never appears publicly.
  - The preference works for pending and locked hosts.
  - Deactivating a language gives `effective_locale=en`.
  - The website requires `preferred_locale`.
  - All three payload builders return the same new fields.
- **B2:** each route returns 403 without its permission. The English protections hold. Optimistic locking returns 409. Import limits and protections hold. Every change is audited (and visible in the audit browser). The UI matches the existing admin design.
- **B3:**
  - Rendering English equals all 4 original JSON files.
  - The host-terms hash equals `590e757a…`.
  - Any English change to host terms, by publish, sync or rollback, is blocked unless the config is bumped.
  - Acceptance stores `locale` and `translation_version`; acceptance is refused on a hash mismatch.
  - Untranslated or stale legal groups are served entirely in English.
- **B4:**
  - Existing suite passes with English text unchanged.
  - A published `ml` test bundle localizes validation errors, toasts, errors and notifications, including re-rendering at read time.
  - Admin requests stay English.
  - `account_inactive` and `stories_age_restricted` codes are present.
- **W1/F1:**
  - First paint in the cached language with no English flash.
  - Instant switching without reload or restart.
  - Offline uses the cache or English.
  - The plural table matches Intl.
  - The fallback drift tests pass.
  - Existing tests pass with no extra network calls.
- **W2/W3/F2/F3:**
  - English UI is pixel-identical to the baseline screenshots.
  - Every `t()` key exists.
  - Selector in every agreed placement.
  - Registration sends the language; Settings PUTs it; login applies the server preference; a change on one device reaches the other through the realtime `account` topic.
  - Text-matching logic removed.
- **R:** `ur`, `sd-Arab` and `ks-Arab` mirror correctly; no clipped Indic text in `ml`/`ta` on the checked screens.
- **T:** every file validates; nothing is published; no value marked admin or approved is overwritten.

**VERIFY**
- **Backend:**
  ```
  cd luvzy-backend
  php artisan test --compact
  vendor/bin/pint --test
  php artisan route:list --path=i18n
  DB_DATABASE=/tmp/luvzy-i18n.sqlite php artisan migrate:fresh --seed   # scratch database only, never the dev database
  php artisan i18n:sync --publish-en   # run twice: no new version
  php artisan i18n:validate
  curl -i :8002/api/v1/i18n/languages            # expect ETag
  curl -i -H 'If-None-Match: <etag>' …           # expect 304
  ```
  Also check that no `Set-Cookie` appears on public responses, and run the admin build: `npm run build`.
- **Website:**
  ```
  cd luvzy-website
  node scripts/i18n/sync-fallback.mjs --check
  npx tsc -b && npm run lint && npm test && npm run build
  ```
  Baseline is 5 known vitest failures, per `verification.md`.
- **App:**
  ```
  ~/development/flutter-3.32.8/flutter/bin/dart format --set-exit-if-changed lib test tool
  ~/development/flutter-3.32.8/flutter/bin/flutter analyze
  ~/development/flutter-3.32.8/flutter/bin/flutter test
  ```
  Include widget tests for `sat-Olck` (date picker opens with English Material strings, no exception) and `ur` (RTL), plus screenshot tests in en, ml and ur. There is no device, so this is stated as not verified on a device.
- **Manual / ui-verifier (website, Chrome):**
  - Compare English against "before" screenshots.
  - Check `ml` (long strings), `hi`, `ur` (RTL), and `sat-Olck` (missing-glyph check on macOS).
  - Pages: landing, login/register, home, explore, likes, chat, calls, wallet, earnings, host plans, settings, notifications, verification-pending consent, terms, privacy, guidelines, FAQ, contact us.
  - Switch language while signed in and confirm the change reaches a second tab or device.
  - Exercise the admin flows end to end: create, translate, review, publish, roll back, import/export, preview.
- **Continuity:** the orchestrator writes this plan to `luvzy-backend/docs/ai/current-task.md` and `decisions.md`; specialists do not commit.

Relevant paths:
- `/Users/edisonkpaul/Documents/Own/luvzy/luvzy-backend/config/legal.php`
- `/Users/edisonkpaul/Documents/Own/luvzy/luvzy-backend/app/Services/Legal/HostTermsService.php`
- `/Users/edisonkpaul/Documents/Own/luvzy/luvzy-backend/app/Http/Middleware/EnsureVerifiedMember.php`
- `/Users/edisonkpaul/Documents/Own/luvzy/luvzy-backend/app/Services/Admin/AdminAuditService.php`
- `/Users/edisonkpaul/Documents/Own/luvzy/luvzy-backend/routes/api.php`
- `/Users/edisonkpaul/Documents/Own/luvzy/luvzy-backend/routes/web.php`
- `/Users/edisonkpaul/Documents/Own/luvzy/luvzy-website/src/services/customerApi.ts`
- `/Users/edisonkpaul/Documents/Own/luvzy/luvzy-website/src/app/App.tsx`
- `/Users/edisonkpaul/Documents/Own/luvzy/luvzy-app/lib/main.dart`
- `/Users/edisonkpaul/Documents/Own/luvzy/luvzy-app/lib/core/network/customer_api.dart`

# UI/UX recommendations (ui-ux-designer)

STATUS: PASS (the spec is ready. The layout fixes in section 2 have to ship with the feature, or Indic and RTL languages will look broken.)

SUMMARY: Every new piece reuses existing patterns: `ModalPortal` + `.dialog-card` + `useDialogAccessibility` on the web, `showModalBottomSheet` in Flutter, and the Users/HostPlans/Spotlight/Audit patterns in admin. The main risks today are uppercase with wide letter-spacing, line-heights of 1.0–1.1 on headings, physical left/right CSS, and no plan for fonts that system fonts don't cover. I measured the 375px landing header: the gap between the logo (ends at 140px) and `.top-right` (starts at 245px) is about 105px, so a 36px icon-only globe button fits without rearranging anything.

FINDINGS:

**1. Placements**

**Shared web component: `LanguagePickerDialog`** (new, in App.tsx next to `BlockedProfilesDialog` at App.tsx:5423, which is the pattern to copy)
- Structure: `ModalPortal` → `section.dialog-card[role=dialog][aria-modal][aria-labelledby]` → `.modal-close` (X icon) → h2 "Choose language" → `input type=search` (label "Search languages", matches native name, English name and code) → a scrollable `ul.nc-language-list` (`max-height:min(60dvh,520px); overflow:auto`).
- Rows: each is a `<button>` showing `<span lang={code} dir={dir}>{native}</span>` plus `<small lang="en">{english}</small>`. The current row gets `aria-current="true"`, a `Check` icon and the visible text "Current". Order: English, then Malayalam, then the backend order. Search filters the list but keeps that order.
- Keyboard: Up/Down/Home/End move a roving focus through the rows, so nobody has to Tab 23 times. Enter applies. Escape closes, and focus goes back to the trigger (`useDialogAccessibility` already does this). An `sr-only role=status` announces "N languages".
- States:
  - Loading: 3 skeleton rows plus "Loading languages…" (role=status).
  - API failure or offline: show the cached or bundled list (at least English and Malayalam), a `.form-error` saying "Couldn't load all languages", and a `link` Retry button.
  - No search match: "No language matches '…'" with a Clear search button.
  - Applying: the row shows a spinner and the other rows are disabled.
  - Apply failed: revert the selection and show `role=alert`.
  - Success: set `document.documentElement.lang/dir`, close, and show a toast through `ToastHost`.
- Mobile: full-width card with the search field sticky at the top. Tablet and desktop: the existing `dialog-card` width.

**Website placements**
- **Header, signed out** (App.tsx:562): add a button before `.landing-sign-in`. At 741px and up it shows `Globe` + native name, styled like `.btn.ghost.landing-sign-in` (overrides.css:31). At 740px and below it is icon-only, 36×36, styled like `.landing-mobile-menu` (overrides.css:134). Accessible name: "Language: മലയാളം. Change language". Also add a "Language" row to `.landing-mobile-dropdown` (App.tsx:566).
- **Header, signed in:** don't add a header control. Add a "Language" entry to `.nc-site-menu` (App.tsx:564) that opens the dialog.
- **Registration** (App.tsx:976, after Full name):
  - A `div.field.nc-field` with `span#pref-lang-label` "Preferred app language *" and a button styled like the `.nc-phone-input` box (native name + `ChevronDown`, `aria-labelledby="pref-lang-label pref-lang-value"`, `aria-haspopup="dialog"`).
  - Preselect the current UI language. Help text: "You can change this anytime in Settings."
  - Send `preferred_language` in `customerApi.register` (App.tsx:922).
  - Show a backend 422 through the existing `nc-field-error`.
- **Settings** (App.tsx:5166, the Account group, and also the 'account' section at 5180): add a `SettingsLink` with the `Languages` icon, title "App language", the current native name as the description, and `onClick` opening the dialog. `SettingsLink` (5107) needs a `descriptionLang` / `descriptionDir` prop so the `<small>` gets the right `lang` and `dir`.

**Flutter placements**
- **Shared component: `showLanguageSheet()`**, copying `report_member.dart:31` (`isScrollControlled`, `AppTokens.surface`, add `useSafeArea:true`).
  - Layout: `DraggableScrollableSheet` (initial 0.7) → title → `TextField` (prefix `Icons.search`) → `ListView` of `ListTile`s.
  - Each title is `Text(native, locale: Locale(code), textDirection: rtl?)`, the subtitle is the English name, and the current row has a trailing `Icons.check` plus `Semantics(selected:true)`.
  - Loading: `LoadingSkeleton` (app_widgets.dart:225). Error or offline: `StateNote` (188) plus an `OutlineButton` Retry, and the list cached in `shared_preferences`.
- **Welcome** (auth_screens.dart:89–105): turn the header into a `Row`: logo, `Spacer`, then a chip that copies the 18+ chip style (113–142) with `Icons.language` + native name, at least 48dp tall.
- **Register** (auth_screens.dart:951, before "Profile type"): `InkWell` + `InputDecorator(labelText:'Preferred app language', suffixIcon: Icons.expand_more)`, with `errorText` from `_fieldError('preferred_language')`.
- **Settings** (settings_screens.dart:72): add a first `ListTile` "App language" above the `SwitchListTile`s, with a chevron.
- **App root** (main.dart:33): `MaterialApp.router` needs `locale`, `supportedLocales` and `localizationsDelegates`. `AppLocales.supported` (app_locales.dart:4) is en-IN only.

**2. Layout risks and minimal fixes**

| Risk | Where | Fix |
|---|---|---|
| Uppercase plus letter-spacing breaks Indic conjuncts and disconnects Urdu joining | `.eyebrow` (styles.css:3, .18em), `.landing-overline` .2em, `.nc-settings-hero .eyebrow` .32em, `.nc-profile-hero .eyebrow` .28em, `.nc-explore-eyebrow`, `.nc-call-activity-eyebrow`, `.nc-home-hero-eyebrow`, `.landing-step-number`, `.landing-footer-column strong` (overrides.css); Flutter `Eyebrow` (app_widgets.dart:41–46) | One rule: `html:not(:lang(en)) :is(those selectors){letter-spacing:normal;text-transform:none}`. In `Eyebrow`, only uppercase and letter-space when the language code is `en`. Write translation source strings in sentence case: JSX currently hardcodes caps ("A MORE PERSONAL WAY TO MEET", App.tsx:755). |
| Line-heights too tight for tall scripts | `.landing-copy h1` 1.01–1.06, `.auth-art h2`, `.nc-auth-intro h1`, `.landing-section h2` 1.1, `.nc-settings-hero h1` 1.05, `.nc-notif-action` 1, `.btn` 1.15; Flutter welcome title `height:1.08, letterSpacing:-1.5` (auth_screens.dart:227), theme headlines 1.12/1.2 with negative tracking | `html:not(:lang(en)) :is(h1,h2,h3,.btn){line-height:1.35}`, plus `:lang(ur),:lang(sd),:lang(ks){line-height:1.9}` on body. In `buildAppTheme`, pick the text theme by locale: height 1.35 and letterSpacing 0 for non-Latin locales. |
| Text overflow when strings grow 30–60% | `.nav-btn{white-space:nowrap}` (styles.css:614), `.landing-join` 10px at mobile, `.pill{white-space:nowrap}`; `_WelcomeButton` (auth_screens.dart:329–361) has fixed height 56 and a centred `Stack` that the arrow overlaps | For non-en languages, raise the `.top-nav` hide breakpoint from 1130px to about 1280px. Let `.landing-join` / `.pill` wrap (`white-space:normal; line-height:1.2`). Flutter: replace the `Stack` with padding of 58 on each side + `Text(maxLines:2, textAlign:center)` + `PositionedDirectional(end:8)`, and change `height:56` to `constraints: BoxConstraints(minHeight:56)`. |
| RTL alignment | 32 `text-align:left` (styles.css 9, overrides.css 23, e.g. `.nc-settings-row`, `.nc-settings-nav button`); `.top-right{margin-left:auto}` (overrides.css:5,9; styles.css:615); `.nc-chat-unread-badge right:-7px` (shared-site-chrome.css:28); Flutter `Alignment.centerLeft` (auth_screens.dart:97,103), `EdgeInsets.only(left:48)` (996) | Use `text-align:start`, `margin-inline-start:auto`, `inset-inline-end`. Flutter: `AlignmentDirectional.centerStart`, `EdgeInsetsDirectional.only(start:48)`. |
| Direction-dependent icons | `ArrowRight` / `ArrowLeft` / `ChevronRight` (landing CTAs, `.nc-back`, `SettingsLink` chevron, site menu) | Add a class `.nc-dir-icon` and `[dir=rtl] .nc-dir-icon{transform:scaleX(-1)}`. In Flutter, Material `Icons.arrow_forward` mirrors automatically. |
| Numbers flipping in RTL | `.nc-phone-input` and `.nc-otp-cells` (App.tsx:980–981) | `direction:ltr` on both; wrap coin amounts and phone numbers in `<bdi>`. |

**3. Admin module structure**

- **Navigation:** add to the Administration group in `AdminLayout.tsx:35–38`: `{ label:'Languages & Translations', href:'/admin/languages', Icon: Languages, permission:'languages.view' }`.
- **Page** `pages/Admin/Languages/Index.tsx`:
  - Heading block copied from Users Index (small eyebrow, h1, description).
  - Tab nav as `Link`s, copying Spotlight/Index.tsx:59: `?tab=languages|translations|versions`.
  - Stats: 4 cards in a `users-summary` grid (`sm:grid-cols-2 xl:grid-cols-4`), not 8 separate ones:
    - Languages: total, with "x active · y inactive"
    - Average completion: % with a bar
    - Published / unpublished strings
    - Missing translations: links to the translations tab with the missing filter set
- **Languages tab:**
  - Reuses `admin-table-panel`, `admin-table-toolbar` (search, status, direction), the `admin-table-scroll` region at `min-w-[1100px]`, `AdminTablePagination`, and the empty-row pattern from Users.
  - Columns: Order (the drag + up/down buttons from Users, App Users Index), English name, native name (`lang`/`dir`), code, a direction badge in the `AdminTableStatus` style, active as a `role=switch` like Users, completion (text % plus a decorative bar), version, created/updated, actions (Preview, Edit).
  - Add/Edit opens an `admin-dialog--medium` form like HostPlans/Index.tsx:44–54. Code can't be changed after creation.
  - Deactivating goes through `AdminReasonDialog` and states how many users will fall back to English.
- **Translations tab:**
  - Toolbar: search by key or value, a required target-language select, module select, status select (missing / draft / in review / published).
  - Table: select checkbox, key (monospace), module, English source, translation (inline textarea with the target `lang`/`dir`; Ctrl+Enter saves, Escape cancels), status badge (`AdminTableStatus`), updated by/at, history.
  - Inline validation: placeholder tokens must match the source; warn when a translation is more than 160% of the source length.
  - When rows are selected, a sticky bulk bar appears: Submit for review / Publish / Revert to draft / Export.
  - Import and Export buttons in the header, copying the Users export dialog. Import shows a dry-run summary (new / changed / errors) before committing.
  - Publish goes through `AdminConfirmDialog` (primary tone, with counts). Success is shown with `FlashToast`.
- **Versions tab:** table of versions with View diff and Rollback (`AdminReasonDialog`, danger). Each version links to Audit Logs filtered by subject (Audit/Index.tsx), not a duplicate log.

**4. Fonts**
- **Web:** Inter is named in the font stack (styles.css:3) but no stylesheet loads it, so users get system fonts. That's fine for Latin and the major Indic scripts:
  - Android: Noto for Devanagari, Bengali, Gurmukhi, Gujarati, Odia, Tamil, Telugu, Kannada, Malayalam.
  - Windows: Nirmala UI.
  - Apple: built-in Indic fonts.
- **Gaps:**
  - **Ol Chiki** (Santali) is missing on older Android and, I believe, on Apple platforms. Self-host a Noto Sans Ol Chiki subset with `@font-face { unicode-range: U+1C50-1C7F; font-display: swap }` and add it to the stack. Because of `unicode-range`, it only downloads when Ol Chiki text appears.
  - **Urdu, Sindhi, Kashmiri** render as Naskh on Android, not Nastaliq. That's acceptable; Noto Nastaliq Urdu is large and needs a line-height of about 2.
  - **Manipuri** in Meetei Mayek has the same gap as Ol Chiki.
- **Weights:** system Indic fonts often have no 800–900 weight, so bold is faked. Cap non-Latin headings at 700, including the Flutter `w900` at auth_screens.dart:228.
- **Flutter:** bundle `NotoSansOlChiki` (about 20KB) in pubspec `fonts:` and add `fontFamilyFallback:['NotoSansOlChiki']` in `buildAppTheme`. The picker shows every native name before a language is chosen, so the fallback has to be there from the first launch.

FILES: luvzy-website/src/app/App.tsx, dialog.tsx, useDialogAccessibility.ts, shared-site-chrome.css, overrides.css, src/styles.css, index.html; luvzy-app/lib/features/auth/presentation/screens/auth_screens.dart, features/settings/presentation/screens/settings_screens.dart, core/widgets/app_widgets.dart, core/constants/app_tokens.dart, core/localization/app_locales.dart, app/theme/app_theme.dart, features/safety/presentation/widgets/report_member.dart, pubspec.yaml; luvzy-backend/resources/js/components/admin/{AdminLayout,AdminConfirmDialog,AdminReasonDialog,AdminTableStatus,AnalyticsFilterBar}.tsx, pages/Admin/{Users/Index,HostPlans/Index,Spotlight/Index,Audit/Index}.tsx, resources/css/app.css (all under /Users/edisonkpaul/Documents/Own/luvzy/).

EVIDENCE: I checked the landing header live at 375px: logo 15–140px, `.top-right` 245–360px, header 64px tall, `html lang="en"`, and the computed font stack starts with Inter, which isn't loaded. I counted the CSS patterns with a script. The admin, Flutter and settings screens I reviewed from source only.

RISKS:
- Not verified in a browser: the signed-in header at 1131–1440px with long labels, and any real RTL rendering.
- Not run on a device: the Flutter app. Also unchecked: Android minSdk for Ol Chiki coverage.
- Flutter's `GlobalMaterialLocalizations` doesn't support several of these locales (for example sat, mni, ks, doi). It needs a fallback delegate that uses English Material strings while still setting RTL `Directionality`.
- Open product questions:
  1. Is the admin panel itself English-only? (I assumed yes.)
  2. Is Manipuri written in Bengali script or Meetei Mayek, and is Santali in Ol Chiki only?
  3. Are English and Malayalam pinned to positions 1 and 2, or can admins reorder them?
  4. Must a different admin approve "review", or can the author approve their own?
  5. Should a language chosen before sign-up preselect the registration field? (I recommend yes.)

RECOMMENDATION:
  UI SPEC: As in sections 1–3. Copy: "Choose language", "Search languages", "Current", "Preferred app language", "You can change this anytime in Settings.", "Couldn't load all languages. Showing saved list.", "Retry".
  VERIFY:
- Landing and registration at 375, 768 and 1440px in en, ml, ur (RTL) and sat (Ol Chiki).
- Picker: keyboard only (Tab, arrows, Enter, Escape, focus return) and with a screen reader (row name, Current state, lang).
- Offline and 500 responses on the language list.
- Settings row text wrapping; the signed-in top nav at 1131–1440px in Malayalam; OTP and phone fields staying LTR in Urdu.
- Flutter welcome, register and settings on 360dp and 412dp Android at 1.3× text scale.
- Admin tables at 375px (horizontal scroll), inline edit, bulk publish and rollback.

# String audit (explorer)

STATUS: PASS

SUMMARY: The audit is complete, but the counts are approximate: they come from grep heuristics, not a string extractor. The total is roughly 1,000–1,300 unique English UI strings on the website, about 10,000 words of long-form legal/FAQ content, roughly 700–900 literals in the Flutter UI, and about 150–250 backend messages plus the ~100 ApiActionToast/notification copy strings. There is no i18n infrastructure in any of the three projects: no `lang/` folder, no Mail classes, no FCM, and the only locale setting is `en` / `en_IN` hard-coded. Locale-sensitive output is already hard-coded to `en-IN` in both the website and Flutter.

FINDINGS:
- Website, `luvzy-website/src/app/App.tsx` (5504 lines): about 45 top-level components, from `Header` (`:451`) and `Landing` (`:740`) through `AuthPage` (`:769`), `HomePage` (`:993`), `ProfileDirectoryPage` (`:2214`), `CallScreen`/`RandomCallFlowDialog` (`:2832`), `ChatsPage` (`:3371`), `CallsPage` (`:3825`), `EarningsPage` (`:3941`), `HostPlansPage` (`:4157`), `CoinPackagesPage` (`:4285`), `NotificationsPage` (`:4583`), `ProfilePage` (`:4764`), `EditPage` (`:4941`), `SettingsPage` (`:5117`), `SafetyPage` (`:5247`), `Empty` (`:5500`). Pattern counts: 176 `aria-label`, 50 `title=`, 30 `alt=`, 13 `placeholder`, about 95 `setError`/`setNotice`/`showToast` sites, 19 toast sites.
- Website document title: `App.tsx:365` builds a title from a chain of path checks, with a slug fallback that is not localized. Static `index.html:9` (`LUVZY — Meet, Talk, Connect`) and `index.html:7` meta description.
- Website dynamic strings: `App.tsx:551`, `:554` and `:714` use template literals with counts and times. `App.tsx:1376-1377` uses `Intl.RelativeTimeFormat(undefined, …)`. `App.tsx:1424` uses `Intl.NumberFormat('en')`. Hard-coded `'en-IN'` appears at `App.tsx:525`, `:3181`, `:4011`, `:4013`, `:4127`, `:4133`, `:4141`, `:4146` and `:4344`. Dates use `undefined` (browser locale) at `App.tsx:3754-3789`. Plurals are hand-written: `Coins` and `coins` (`App.tsx:554`, `:3181`) and the `${n} coins` pattern at `App.tsx:4344`. `App.tsx:58` hard-codes `'en-US'`.
- Website services: `luvzy-website/src/services/customerApi.ts` (538 lines) has about 20 literal fallback or error strings. Server messages are displayed directly: `customerApi.ts:293`, `:300`, `:509` and `:513` (`body.message` fallback). `ApiRequestError` at `:311`. Call toasts and copy are in `callSession.ts:53`, `:94-110`, `:131`, `:177-241`, `:604` and `:637`, about 25 strings. `realtime.ts:109` and `razorpay.ts:38-43` have further errors.
- Website validation: `luvzy-website/src/utils/validation.ts:2-20`, 5 literals, plus `:18-20` withdrawal eligibility text (including the "₹500" minimum, which is hard-coded).
- Website content JSON (word counts from `wc -w`): `app/terms-of-service-content.json` about 4,400 words; `app/privacy-policy-content.json` about 2,300; `app/faq-content.json` about 2,100; `app/community-guidelines-content.json` about 2,000. Total about 10,800 words, roughly 800 text entries. Also `TermsOfServicePage.tsx`, `PrivacyPolicyPage.tsx`, `CommunityGuidelinesPage.tsx`, `HelpFAQPage.tsx` are thin renderers of these JSON files.
- Other website pages: `ContactUsPage.tsx` (452 lines), `DeleteAccountPage.tsx` (166), `FeaturedSpotlightPage.tsx` (143), `CallScreen.tsx` (358).
- Flutter: `luvzy-app/lib/main.dart` sets `MaterialApp.router(title: 'LUVZY')` with `supportedLocales: AppLocales.supported` (`lib/main.dart:38`). `lib/core/localization/app_locales.dart:4-5` defines only `Locale('en','IN')`, and there is no `localizationsDelegates` entry, no `l10n.yaml`, no `intl` in `pubspec.yaml`, and no ARB files. Framework strings (date pickers, dialogs) therefore use Material defaults for en_IN.
- Flutter literal counts by folder (heuristic, multi-word quoted literals): wallet 102, stories 97, calls 151, discovery 80, settings 47, auth 54, profile 58, chat 35, safety 18, core 31, app 1. Total about 675. Plural handling is ad hoc: `chat_screens.dart:285` and `:519`, `home_screen.dart:1479`. Currency is hand-formatted: `wallet/data/earnings_models.dart:12-24`, `wallet_models.dart:76`, `calls_screen.dart:382`, `:1078`, `earnings_screen.dart:694`. `wallet_models.dart` and `calls_screen.dart` both hard-code `₹`.
- Flutter API and state: `luvzy-app/lib/core/network/customer_api.dart` (base URL logic at `:225-280`, `:423` enforces https in release, `:445` builds `/api/v1` paths, `:561` error class). `lib/core/errors/app_failure.dart:2-11`. Server messages are read at about 97 `.message` sites across `lib`. Riverpod: about 28 files contain provider declarations, in per-feature `presentation/state` and `data/repositories`. Feature layout is `features/{auth,calls,chat,discovery,profile,safety,settings,stories,wallet,session}` with `screens/`, `widgets/`, `state/`, `data/` and `domain/`. `features/session` has no literals.
- Backend: no `lang/` or `resources/lang` directory. `config/app.php:81-85` sets `locale`, `fallback_locale` and `faker_locale` from env, all defaulting to English. No `app()->setLocale`, no `Accept-Language` handling, and no `__()` calls except `Controllers/Admin/AdminPasswordResetController.php:57`.
- Backend JSON messages: 34 `'message' =>` literals across `app/Http/Controllers`, in 14 controller files. `app/Services/Calls/CallException.php:49` returns `message` JSON for call errors. Exception messages are plain strings: `app/Services/Auth/OtpChallengeService.php:164` and `:217` (`'The verification code is invalid or expired.'`), and `app/Services/Auth/TwilioSmsOtpSender.php:37` (SMS body: `"Your LUVZY sign-in code is {$code}. It expires in 5 minutes…"`).
- Backend validation: 98 Requests under `app/Http/Requests`, of which 8 define custom `messages()`. These 8 contain 17 custom messages. The other 90 use Laravel default English messages, which are not translated.
- Backend notifications: `app/Services/Notifications/MemberNotificationService.php:60` stores `UserNotification` rows with `title` and `message` strings rendered at write time (`:31-65`, truncated to 160/500 chars). About 27 call sites use `notifyMember`/`MemberNotificationService`. Admin-managed `NotificationTemplate` (`app/Models/NotificationTemplate.php:12`, channel/title/message) and `NotificationCampaign` / `DeliverNotificationCampaign` also store rendered text.
- Backend toasts: `app/Support/ApiActionToast.php` builds `title`/`message` toast payloads (about 14 literal copies). `app/Http/Middleware/AttachApiActionToast.php` attaches them. Also `app/Events/*` (about 10 broadcast events) and `app/Listeners/*` (4) produce story-related copy.
- Mail: none. No `Mailable` classes, no `app/Mail`, no `app/Notifications`, no `resources/views` mail templates (only `app.blade.php` and `welcome.blade.php`).
- Push (FCM/APNs/Expo): not found. `grep` for fcm, firebase and push in app/config/Services returned only Pusher/Reverb broadcasting config (`config/broadcasting.php:14`, `:49`).
- SMS/OTP: Twilio is the only SMS path (`app/Services/Auth/TwilioSmsOtpSender.php`), with `SmsOtpNotConfigured` and `SmsOtpDeliveryFailed` exceptions.
- Registration: `routes/api.php:23` (website OTP register), `:31` (app register), `:38` (legacy `/auth/register`). Controllers are `app/Http/Controllers/Api/Website/Auth/WebsiteOtpAuthController.php`, `Api/App/Auth/AppAuthController.php` and `Api/CustomerAuthController.php`, all delegating to `app/Services/Auth/CustomerRegistrationService.php`.
- User preferences: `app/Models/UserProfile.php:14` has `notifications_enabled`, `interests` (array), `city`, `occupation`, `bio`, `account_type`. No language, locale, `preferred_language` or spoken-languages field was found anywhere in `database/migrations`, `app/Models`, or `app/Http/Requests`.
- Shared text: the OTP copy, the "Call ended / Call cancelled / connection was lost" toast family (`callSession.ts:53-110` vs. `CallException`), the "Coins added" success toast, "Continuing without your camera", "The verification code is invalid or expired", the "Recent Withdrawals" / "No withdrawals yet" pattern, and the legal/FAQ copy (privacy policy, terms, community guidelines, FAQ), which is likely duplicated in the app and backend. Estimate about 60–100 near-identical strings. No cross-check was done on the Flutter side for the legal text, so treat this as an estimate.
- Totals (estimates): website UI about 1,000–1,300 unique strings. Website long-form content about 10,800 words. Flutter UI about 675–900 literals (grep-based). Backend about 150–250 messages (34 controller JSON messages, 17 custom validation messages, ~27 notification call sites, 14 toasts, plus exception strings).

FILES: /Users/edisonkpaul/Documents/Own/luvzy/luvzy-website/src/app/App.tsx (lines 58, 365, 525–554, 714, 1376–1424, 3181–3183, 3754–3789, 4011–4146, 4344–4511), luvzy-website/src/services/customerApi.ts, luvzy-website/src/services/callSession.ts, luvzy-website/src/utils/validation.ts, luvzy-website/index.html, luvzy-website/src/app/*-content.json, luvzy-app/lib/main.dart, luvzy-app/lib/core/localization/app_locales.dart, luvzy-app/lib/core/network/customer_api.dart, luvzy-app/lib/core/errors/app_failure.dart, luvzy-backend/config/app.php, luvzy-backend/app/Services/Auth/TwilioSmsOtpSender.php, luvzy-backend/app/Services/Auth/OtpChallengeService.php, luvzy-backend/app/Services/Notifications/MemberNotificationService.php, luvzy-backend/app/Support/ApiActionToast.php, luvzy-backend/app/Models/UserProfile.php, luvzy-backend/routes/api.php.

EVIDENCE: `find`/`ls` layout of the three projects; `grep -c` for aria-label, placeholder, title=, toast, setError, toLocale*, Intl, `${`; `grep -n` for `document.title`, `toLocaleString|Intl|en-IN`, `throw new Error`, `body.message`; `wc -w` on the four JSON files; `grep` for `'message' =>` and `"function messages"`; `grep` for locale, setLocale, Accept-Language, `__(`, `lang`, `fcm|firebase|push`, Mailable and Notification classes; Flutter `grep` for `MaterialApp`, `supportedLocales`, `Locale(`, `intl`, `DateFormat`, `₹` and `.message`. Several greps were not run because the read-only guard blocked nested shells and output redirection; those counts were produced with simpler commands instead.

RISKS:
- All counts are regex heuristics and can be off by 20–30%. The website App.tsx total is the least certain: many strings are JSX text nodes without quotes, which the grep did not count.
- Flutter counts include some non-UI literals (keys, routes, dev strings).
- The Flutter and website legal text duplication was not compared directly.
- Admin panel (`luvzy-backend/resources/js`) was excluded as requested.
- Backend validation: the Laravel default English messages come from the framework and would need the `lang/` directory to localize.
- Date/currency formats are hard-coded to en-IN and INR; a localization effort will need to decide whether currency and timezone policy change per locale.

RECOMMENDATION: Pick a source-of-truth format before sizing the work further. A reasonable next step is a targeted extractor pass (for example, a Babel/ESLint AST scan on `luvzy-website/src` and a Dart analyzer scan on `luvzy-app/lib`) to replace these heuristic counts with exact numbers, then decide per backend message class whether it is translated server-side (`lang/`) or mapped client-side from stable error codes. A codes-first approach would reduce backend string work substantially.
