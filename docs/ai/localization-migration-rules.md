# Localization — string migration rules (website + Flutter + backend)

Applies to every package that replaces hard-coded user-facing text with translation keys. Plan: `localization-plan.md`.

## Catalogue
- Source of truth: `luvzy-backend/resources/i18n/catalogue/en/**/*.json`, shape
  `{"format":"luvzy-catalogue/1","keys":{"<key>":{"value":"text" | {"one":"…","other":"…"},"clients":["web"|"app"|"server",…],"note":"context for translators"}}}`.
- Each package writes ONLY its own staging file `catalogue/en/_staging/<package>.json` (named in the brief). Never edit another package's file.
- A key may appear in several files only with an identical value (clients are merged). A different value for the same key is an error. No key may be a prefix of another key (`a.b` and `a.b.c` cannot both exist).
- Key pattern `^[a-z0-9_]+(\.[a-z0-9_]+){1,5}$`: `<group>.<screen>.<element>[.<variant>]`. First segment is one of: common auth registration home profile chat calls stories interests favourites wallet payments earnings withdrawals host_verification notifications settings validation errors legal help emails sms push discovery safety spotlight host_plans.
- Reuse an existing key (search all catalogue files first) when the meaning AND the English text are identical; otherwise create a new key. Use `common.*` for generic words used in many places (Cancel, Save, Close, Retry, Back, Loading…).
- Add a `note` whenever the context is not obvious (button vs title, what a placeholder means, max length).

## Values
- The English value must be byte-identical to today's visible text, so English UI and existing tests do not change.
- Placeholders: `{name}` (lowercase snake_case). Never concatenate translated fragments; one sentence = one key with placeholders.
- Counts: a value whose wording depends on a number is a plural object `{"one":"{count} coin","other":"{count} coins"}` and is called with `count`. If today's English shows the same word for 1 and many, a plain string is fine.
- Money/coins/dates: pass already formatted strings (`formatInr`, `formatNumber`, `formatDate` on web; existing helpers or MaterialLocalizations on Flutter) as placeholder values. Keep `₹`, INR, coin numbers and all financial logic unchanged. Latin digits.
- Links/bold inside a sentence: web `<Trans k params={{ link: <Link…/> }}/>`; Flutter `context.l10n.spans(...)`.
- No HTML in values. No literal `{` `}` other than placeholders.
- Brand "LUVZY"/"Luvzy" stays as is inside values.

## Do NOT translate
User-generated content (names, handles, bios, interests text, chat messages, comments, story captions), admin-written content (notification campaigns, plan and coin package names from the API), identifiers, URLs, codes, transaction references, phone numbers, OTP digits, enum values sent to the API, CSS classes, test ids, console/dev-only logs.

## Server messages
Server responses already arrive localized (`X-Luvzy-Locale`). Clients keep showing `message` from the server where they do today. Logic must never compare against English message text — compare `code` or HTTP status instead.

## Process
1. Convert strings in your files only. Keep markup, classes and behaviour identical.
2. Add keys to your staging file, then regenerate the client fallback (web `npm run i18n:sync`; Flutter `dart run tool/i18n/sync_fallback.dart`). Never hand-edit generated files.
3. Run the checks: web `npx tsc -b --noEmit`, `npm run lint`, `npm test` (baseline: 5 known failures), `node scripts/i18n/sync-fallback.mjs --check`; Flutter `dart format --set-exit-if-changed lib test tool`, `flutter analyze`, `flutter test`, `dart run tool/i18n/sync_fallback.dart --check` (pinned SDK `~/development/flutter-3.32.8/flutter/bin`).
4. Report remaining hard-coded strings in your scope (should be none) and any text you deliberately left (with reason).
