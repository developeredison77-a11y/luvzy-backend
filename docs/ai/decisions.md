# 2026-11-13 — Terms page belongs to the public website

- **Area:** `/terms` public page.
- **Decision:** Remove the Laravel Terms route, Blade view and CSS; serve the screenshot-based public page from `luvzy-website`.
- **Rationale:** User explicitly requested the page in the website and asked to remove it from the admin/backend project.
- **Approved by:** user request.
- **Recorded by:** Codex.

# Decisions

## 2026-11-15 — Home profile detail authorization

- **Area:** Profile detail opened from a backend Home listing.
- **Decision:** Home profile cards use authenticated `GET /api/v1/home/profiles/{user}`; return only eligible counterpart profile fields and interaction state. The detail page persists interest via the existing interaction endpoint. Missing or denied profiles render unavailable without fixture fallback.
- **Rationale:** Keep Home dynamic through profile navigation and reauthorize each target at read time.
- **Approved by:** User request; follow-up resolves independent judge finding.
- **Recorded by:** Codex.

## 2026-11-13 — Admin Cities state selection

- Keep the existing `/admin/cities` routes, `cities.manage` authorization, audit trail, schema and registration APIs.
- Use one server-owned config list for India’s states/UTs. The admin form selects a state/UT; the backend derives its canonical name and two-character code from the selected code, so clients cannot save a mismatched pair.
- Approved by: user request. Recorded by: Codex.

## 2026-11-13 — Local demo OTP routing by account availability (SUPERSEDED by OTP-first registration handoff)

- **Area:** Shared OTP service plus App/Website request contracts.
- **Decision:** Historical behavior: local/testing requests for unlinked numbers returned `registration_required` before OTP verification. Superseded: all valid numbers receive OTP; verified unlinked numbers receive a one-time registration token. Production request responses remain generic; stored but unverified phones become verified after successful OTP.
- **Rationale:** Make demo sign-in useful without creating auth challenges that can never sign in, while retaining production anti-enumeration and phone-possession proof.
- **Approved by:** User request for existing-account home routing and new-number registration routing.
- **Recorded by:** Codex.

## 2026-11-13 — Accurate OTP eligibility guidance

- **Area:** Website and App OTP request response messages.
- **Decision:** In local/testing, explain that `123456` is usable for phone sign-in only when the number is already linked, or during authenticated phone linking after account credentials are accepted. Keep production responses generic and retain placeholder challenges and eligibility checks.
- **Rationale:** The previous demo message implied every request had a verifiable challenge, but unknown/ineligible numbers intentionally receive a placeholder to prevent enumeration.
- **Approved by:** User report of immediate OTP rejection.
- **Recorded by:** Codex.

## 2026-11-13 — Help page ownership

- Keep the customer Help page in the React website, not this Laravel backend. Remove its backend route, Blade view and page-specific stylesheet. Backend Terms links use in-page sections instead of a removed route.

## 2026-11-12 — Public LUVZY Help page

- Expose `/help` through a public `Route::view` outside the admin auth group. Link Help and Connect navigation to this page so reading support content requires no login.
- Keep support contact as an explicit placeholder because no verified customer support address is configured in this checkout. Do not imply the support workflow is live.
- Reuse the public Terms design tokens and logo; provide accessible native disclosure controls for FAQ answers.

## 2026-11-12 — Public Terms of Service page

- Add a standalone Blade page at `/terms` with a dedicated public stylesheet. Match the supplied dark violet responsive design without pulling in the admin shell.
- Keep the supplied page’s “Legal draft · not for publication” warning. Mark unresolved operator, payment, jurisdiction, earnings and contact details with explicit placeholders; do not imply those terms have been verified.
- Reuse the existing transparent LUVZY logo asset and use links to existing/section destinations where customer signup and support routes are not present in this checkout.

## 2026-11-12 — Notification campaign delivery

- User authorized customer account and inbox integration for both Flutter and website. Use in-app delivery only; no push provider exists. Audiences are all active opted-in users, opted-in `boy`/`girl` profiles, or one searched opted-in user. Schedule immediately, once, daily until cancelled, or daily through a selected UTC range.
- Use Sanctum stateful HttpOnly sessions and CSRF for the website; 30-day revocable Sanctum bearer tokens in Flutter secure storage. Historical decision superseded by phone OTP sign-in and OTP-first registration; email/password remains only for existing-account phone linking and legacy auth endpoints. Registration requires adult consent and defaults in-app notification consent to off. Preserve other prototype workflows as local.

## 2026-11-12 — Consistent field-level validation UX

- Disable native browser constraint popups on admin forms and remove HTML `required` attributes. Keep Laravel request validation authoritative and render errors next to their fields with a shared invalid-control style.

## 2026-11-12 — Withdrawal approval without payout details

- Bank details remain visible and retriable when available, but their absence or fetch failure does not block the internal approve decision. Approval changes review status only; it does not initiate or settle a payout, so actual transfer requirements remain separate.
- The independent judge and security review confirmed the existing approval/review permission checks, reason validation, pending-only locked transition, and audit/history behavior remain enforced.

## 2026-11-12 — Shared admin flash presentation

- Render success and error flash messages through one reusable toast component at the bottom-right. Keep field-level validation errors next to their fields.
- Auto-dismiss success after five seconds and errors after eight seconds; support manual dismissal and responsive safe-area spacing without adding a dependency.

## 2026-11-12 — Coin package display reordering

- Keep `display_order` as the catalog's canonical sequence. A drag/drop or keyboard move places one package before/after another, then atomically resequences the catalog and writes an audit event. Reordering is restricted by the existing `coin_packages.manage` permission and adds no schema or dependency.
- Default new packages to available for future purchases. Detail pages are read-only and use the shared admin detail layout; package editing remains in the existing configuration dialog.

## 2026-11-10 — Initial architecture constraints

- Keep the existing Laravel 12 application and database. Use only additive migrations; never reset or recreate data.
- Keep the Zaria checkout read-only. Reuse ideas such as request allowlists, thin controllers, Inertia layouts, and server pagination only after adapting them to LUVZY requirements.
- Treat the website and v23 prototypes as fictional client-side demonstrations, not evidence of deployed backend behavior or financial contracts.
- Keep admin authentication and authorization server-enforced. Build configurable roles and permissions; do not seed a production password or public default admin.
- Private chats and media require a separate least-privilege evidence capability and access audit; general admin pages show metadata only.
- Prototype ₹500 withdrawal minimum, 18+ withdrawal rule, package examples, conversion ratios, and role restrictions remain demonstration behavior until product/finance owners approve them.
- Do not implement or represent payment execution, calls, push delivery, or email delivery as integrated until providers and contracts exist.
- Existing backend path has no Git metadata. Do not create a repository or alter `.gitignore` without instruction.

## 2026-11-10 — Administrator role assignment boundary

- Role assignment applies to existing admin accounts; account creation remains an interactive operator CLI action to avoid password delivery policy assumptions.
- A manager cannot change their own role or grant permissions they do not hold. Only a Super Admin may assign the Super Admin role. At least one other active Super Admin must remain before a Super Admin can be downgraded.
- Role-permission catalog editing remains unavailable until role governance and MFA/recovery policy are approved.

## Pending business decisions

- For admin forms, use `noValidate` and targeted inline errors instead of native browser validation bubbles. Keep Laravel validation authoritative; mark the affected visible control with `aria-invalid` and associate visible feedback accessibly. Do not remove server-side requirements.

- Production auth identity and login factor; admin MFA provider and recovery policy.
- Final admin roles, permission grants, role assignment authority, and break-glass process.
- User account types/statuses and profile moderation/visibility policy.
- Coin precision, INR tax/rounding, purchase/refund/reconciliation rules, revenue recognition, platform commission, and earnings conversion.
- Withdrawal threshold, eligibility, KYC, payout provider, review separation, holds, retry/reversal, and appeal policy.
- Chat evidence access purposes, approvers, retention, and permitted evidence types.
- Story/media retention, removal/restoration rules, report categories, severity, and appeals.
- Notification providers, consent, delivery evidence, campaign approval, and retention.
- Data retention/deletion rules, timezone for reporting, and active-user event definition.


## 2026-11-10 — Story moderation boundary

- Add story metadata and status-history tables as an additive schema. Do not store or serve private media or content until storage authorization and evidence access policy exist.
- Moderators may remove active stories with a mandatory reason and audit record. Restoration remains disabled until policy permits it. Expiration is derived from `expires_at`; media engagement metrics remain unavailable until persisted events are integrated.
- Deletion of users/stories remains restricted by foreign keys pending retention and privacy deletion rules.

## 2026-11-10 — Report evidence and identity access

- User report identity and evidence are omitted from standard GET responses. Access is a separate permission-gated POST operation that requires a case-specific purpose and writes an audit event before returning the requested field in a one-request flash.
- Story report records retain report metadata and reasoned status history only. Evidence and private media are not stored or served because an approved evidence retention/storage policy is absent.
- User identity and report evidence use separate permissions. Audit-list views omit purpose text and sensitive values; a purpose is not a substitute for an approved retention and review policy.

## 2026-11-10 — Profile analytics semantics

- Show stored-field coverage counts and shares for the currently filtered user cohort. Do not label the result “profile completion” or infer required fields until product approves a versioned checklist.
- Aggregate counts only; do not expose field values through the analytics payload. Coverage includes profile row, account type, date of birth, city, occupation, and non-blank bio.

## 2026-11-10 — Dashboard aggregate authorization

- Executive dashboard operational aggregates are returned only when the administrator holds the matching module permission: `reports.review`, `stories.moderate`, `wallets.view`, or `withdrawals.review`.
- Distinguish current moderation backlog from report submissions in the selected period. Story state uses stored status and expiry timestamp. Wallet balances stay grouped by asset/unit; ledger values are entry counts, not cross-asset sums. Pending withdrawal sums remain integer minor units and are not labeled as payouts.

## 2026-11-10 — Notification draft boundary

- Store only in-app title/message drafts, reflecting the prototype's notification surface. No recipient, schedule, campaign, delivery, or engagement state is represented.
- A draft cannot be sent or scheduled from the admin. Only the Super Admin role receives `notifications.templates.manage` initially; the permission remains configurable through role management.
- Create/update requires an operational reason and audit record. Audit before/after values retain title, content length, and a SHA-256 content fingerprint while excluding message text.
- Provider, consent, audience rules, and campaign approval remain pending; no delivery claim or synthetic template is seeded.

## 2026-11-12 — Notification campaigns require delivery and recurrence decisions

- User delegated channel choice and explicitly approved both clients. Use an in-app inbox only (no push provider exists), application timezone UTC, and immediate, one-time, and daily date-range campaign modes.
- Add Sanctum auth/inbox API as required for client delivery. Website uses stateful HttpOnly session cookies; Flutter uses revocable bearer tokens in secure device storage. Keep unrelated prototype workflows local. Revalidate target users at delivery and allow recipients to disable in-app notification preference.

## 2026-11-10 — Story reporting and sort semantics

- Story date filters, list/detail timestamps, and creation analytics disclose and use the configured application timezone (currently UTC); date-only chart buckets are formatted without applying the browser timezone.
- Status sorting uses the same active/expired/removed state derived from status plus expires_at that the table displays. Ties use story ID for stable pagination.
- MySQL sessions use `DB_TIMEZONE` with a UTC default so timestamp grouping and the disclosed app timezone agree. Deployment must keep this setting aligned with `APP_TIMEZONE`; the existing `.env` was not changed.
# Admin demo data seeder (2026-11-11)

- Add an explicitly invoked demo seeder that creates 51 synthetic records per persisted admin listing module. Restrict it to `local` and `testing` application environments and do not invoke it from the default `DatabaseSeeder`, which prevents accidental production seeding.
- Use stable `demo.*` identities and create-only idempotent operations so reruns do not overwrite records an operator has already changed while testing workflows.
- Seed users, profiles, user reports, stories, story reports, coin packages, wallet accounts with matching immutable ledger entries, pending withdrawal requests, notification drafts, and audit rows. Do not seed admin credentials, role/permission changes, payout execution, or media/evidence.

# Violet admin visual direction (2026-11-11)

- Apply the supplied dashboard/table references to the shared admin shell: grouped navigation, dark plum sidebar, rounded pale workspace, generous white panels, and compact violet active states.
- Keep LUVZY's violet as the product accent and retain semantic status colors. Do not add visual-only global search, notification, or column controls without working backend behavior.
- Add dashboard queue/finance KPIs only when the existing permission-scoped metrics are present. No API or authorization behavior changes.
- Give the report/attention panel a 1.75:1 desktop share over the story panel to preserve label and metric readability at the target desktop width. Add top-bar page search over the same permission-filtered navigation only; Enter opens the first result and ⌘K/Ctrl+K focuses the field.

# Admin table styling (2026-11-11)

- Style admin tables through shared CSS so list modules share the reference's tinted header, readable labels, taller rows, and subtle violet hover states.
- Render existing detail/review links as labeled eye icons and existing edit buttons as labeled pencil icons. Do not add inactive ellipsis controls when no additional action exists.

# Admin table pagination (2026-11-11)

- Use a shared pagination footer across all paginated admin tables: result range, page-size selector (10, 25, 50, 100), page indicator, and first/previous/next/last controls.
- Default every admin list and wallet ledger to 10 rows. Keep page-size query values allow-listed and preserve active filters while changing page or page size.


# Sample earnings chart (2026-11-11)

- User explicitly requested a dummy dashboard chart for audio calls, video calls, and chat. Generate deterministic client-side sample coin-unit series based on the selected date range.
- Label the chart, totals, and tooltip as sample values; do not imply they represent persisted earnings or real call/chat accounting. No backend schema, endpoint, or rate policy is introduced.

# Admin date picker styling (2026-11-11)

- Style all existing admin native date inputs from shared CSS so filters, dashboard range controls, and package scheduling fields stay visually consistent without replacing native date input accessibility or behavior.

# Admin calendar popover (2026-11-11)

- Native date input popup styling is controlled by the operating system and cannot match the requested violet design. Use a shared React calendar popover rendered in a portal, with outside-click/Escape dismissal, month navigation, range constraints, clear/today actions, and fixed positioning so admin panels do not clip it. Keep the trigger styling consistent across all admin date fields.


## 2026-11-11 — Advanced dashboard analytics source-of-truth boundary

- Reuse the existing authenticated Inertia `/admin/dashboard` route and permission-aware dashboard service. Do not create parallel analytics endpoints unless the existing response becomes inadequate.
- Report only persisted source records. Wallet credits/debits and balances remain exact coin/unit ledger facts; they are not purchases, revenue, creator earnings, or call/chat consumption without source mappings and accounting rules. Withdrawal requests/review states are not payouts.
- Payment, recognized revenue, refunds/chargebacks, settlement, call/chat billing, presence/activity, and profit remain explicitly unavailable because there are no corresponding persisted event tables or approved revenue rules. Do not add orphan event tables without operational writers and idempotency contracts.
- Reporting range defaults to a rolling last 30 calendar days; timestamps are stored/queried in UTC and bucketed in the selected reporting timezone. Keep point-in-time balances/backlogs separate from period totals.
- SUPERSEDES the 2026-11-11 sample earnings chart decision for the advanced BI dashboard: sample financial values are removed from the production dashboard.


## 2026-11-11 — Wallet ledger analytics index

- Add an additive index on `wallet_ledger_entries.created_at`: dashboard and wallet-period queries filter the immutable ledger by timestamp without constraining the leading `wallet_account_id` of the existing composite index. No historical data is updated.

## 2026-11-11 — Advanced dashboard sample mode

- User explicitly requests dummy data now for the admin dashboard and will wire live analytics later. This supersedes the earlier production-only dashboard display for the current prototype slice, but all sample financial and user metrics must carry a persistent, prominent demo-only label.
- Reuse existing `AdminDemoDataSeeder` for persisted sample admin records; do not store fabricated payment, call, creator-earning, revenue, or payout entries in financial ledgers. Provide deterministic static analytics values for the missing event sources.
- Simplify dashboard controls to custom start/end date only. Preserve filter values in the query string and apply them to date-series and selected-period sample summaries.

## 2026-11-11 — Sidebar navigation and priority counts

- Keep the existing shared `AdminLayout` and every route. Arrange core links in the user-specified operational order; retain Administrators and Audit Logs under Administration.
- Share pending counts as permission-scoped Inertia props, computed once per page response from existing tables: report counts include only `open` and `under_review`; withdrawal count includes `pending`. Return no count to admins lacking the related permission. No schema or endpoint changes.
- Persist desktop collapse in local storage. Keep tablet/mobile navigation in the existing drawer; lock document scrolling while open and restore focus/scroll when it closes.
- All navigation entries, including Dashboard, must be filtered by their route permission (`dashboard.view` for Dashboard). Counts are nullable and permission-scoped; UI hiding supplements, but does not replace, route middleware.

## 2026-11-11 — Shared responsive table presentation

- Keep each module's existing table data, filters, actions, sorting, and pagination. Reuse one violet visual system across native semantic tables, with keyboard-focusable, horizontally scrollable wrappers on narrow screens rather than hiding columns or changing to fabricated mobile data.
- Standardize status and priority chips with a shared component, using neutral chips except for failed/rejected/urgent attention states; leave non-status cell content and existing action affordances intact.

## 2026-11-11 — Admin typography hierarchy

- Use semantic heading levels as the shared typography source of truth across admin pages. Keep responsive page titles below the previous 30px scale, section headings distinct from body text, and metric values smaller than page titles. Preserve existing 12–14px body, table, and control text sizing.

## Admin user editing (2026-11-11)

- Reuse the existing `users.update` permission and require `users.profile.view` for the edit screen and mutation, since the screen includes private profile data. Existing `users.update` grants remain unchanged.
- Editable data: display name plus existing profile fields (`account_type`, `date_of_birth`, `city`, `occupation`, `bio`). Email, password, status, and authentication fields stay outside this form; status keeps its existing reasoned workflow.
- Require an operational reason and audit the actor, subject, reason, and changed field names. Do not copy potentially sensitive profile values into the immutable audit log.
- Use a transaction and serialize edits by locking the user row; no database migration.

## User account and manual presence controls (2026-11-11)

- Preserve existing `active`/`suspended` status semantics and the current reason-required status-history workflow; expose it as a row toggle only for admins with `users.suspend`.
- Add a nullable/unknown-by-default `presence_status` state (`unknown`, `online`, `offline`) for manual admin override. Do not infer or label it as live device connectivity because the application has no presence heartbeat. Require `users.update` and an audit reason for changes.
- Keep account status and manual presence independent, so suspending a user does not invent or alter online presence.

## 2026-11-11 — Admin user account and manual presence controls

- Reuse existing `active`/`suspended` account status service, `users.suspend` permission, status history, reason validation, and audit records for the table switch.
- Add `presence_status` as `unknown`/`online`/`offline`, controlled by admins with `users.update`; store changes in the audit log and require a reason. Label the feature manual because this repository has no live presence/heartbeat source.
- The repository has no customer authentication/API flow to enforce a suspended status. Do not claim the admin status change blocks customer sign-in until that integration exists.

## 2026-11-11 — Standard centered admin dialogs

- Use one shared `.admin-dialog` style for native modal dialogs: viewport-centered, safe-area-aware, bounded to viewport height, internally scrollable, and responsive in width/padding.
- Keep the mobile navigation as a side drawer. Treat the date calendar and story confirmation as modal dialogs so they share center positioning, focus containment, Escape dismissal, and the same visual shell.

## 2026-11-11 — User last-active source

- Do not derive customer activity from Laravel's shared database sessions: session rows lack a guard identity, and admin/customer numeric IDs can overlap. This can misattribute an administrator's session to a customer.
- Show “Activity not tracked” until an authenticated customer activity writer exists. For manual presence actions, show one inverse-state button: Online when current state is offline/unknown, Offline when current state is online. Preserve existing permission, reason, and audit behavior.

## 2026-11-11 — Admin-managed user profile images

- Store only an internal nullable path in `users.profile_image_path`; keep files on the private `local` disk and stream them through `auth:admin` plus `users.view` and `users.profile.view` permissions. Do not expose the storage path or alter customer/mobile APIs.
- Accept JPEG, PNG, and WebP raster images up to 5 MB and 4096×4096 pixels. Store under a server-generated user-scoped directory/name; serve only those image MIME types with private no-store/nosniff headers.
- Use `public/images/defaults/default-image.png` when no image is saved or image loading fails, then show initials if the default asset also fails. Admin upload/replace runs through the existing reason-required edit/audit flow; audit only the field name, audit image reads without file paths/data, preserve omitted PATCH fields, and log path-free cleanup failures.

## 2026-11-11 — Consistent admin record detail pages

- Use a shared responsive detail page header, section card, and labeled field grid across user, report, story, wallet, and withdrawal record views. Keep each module's permission checks, review controls, audit behavior, and return filters in its existing page.
- Use a compact two-column operational layout where review actions are present, then stack sections and fields on narrow screens. Keep primary identity/status in the page header and supporting metadata/history in clearly titled sections.

## 2026-11-11 — Users list sizing

- Scope the smaller typography and denser table rules to the Users page so shared admin headings/tables keep their existing hierarchy elsewhere. Keep mobile filters in two columns without forced minimum widths, make search/date inputs consistent with 40px actions, and give the account switch a 44×44 interaction target around its compact track.

## 2026-11-11 — Reporter descriptions on detail views

- Admins with the existing `reports.review` permission may view the reporter-submitted description directly on user-report and story-report detail pages. Keep report queue payloads limited to metadata, since full descriptions belong in the case detail view.
- Remove the separate evidence-purpose endpoint and prompt. The later decision below supersedes the original plan to retain a separate participant-identity gate. Render descriptions as escaped React text.

## 2026-11-11 — Report target names and links

- Show reported account names to administrators who already have `reports.review`, as explicitly requested for case review. Link names to `/admin/users/{id}` only when the admin also has `users.view`; the user-detail route continues enforcing that permission.
- Remove the separate identity-purpose form, endpoint, flash payload, and permission definition. Do not delete existing permission rows from databases; the legacy permission is unused after this change. Preserve escaped React text rendering and report-detail authorization.


## 2026-11-11 — Reported story link

- Link the reported story reference to `/admin/stories/{id}` only when the administrator has `stories.moderate`. Keep the existing route permission guard as the security boundary; show plain story text otherwise.


## 2026-11-12 — Withdrawal payout snapshots

- Store request-specific payout snapshots separately from general user profiles so each withdrawal remains bound to the selected destination even if user account details change later. Encrypt account holder, bank name, account number, and IFSC fields with Laravel encrypted casts; keep records immutable through the model and block migration rollback while snapshots exist.
- Reveal full details only via a `withdrawals.approve`-guarded, no-store endpoint after an approver opens the dialog; audit access without recording payout fields. Require the snapshot in the server-side approval service, not only in the UI.
- Seed only synthetic values, marked `is_demo`; the existing checkout has no customer auth/API and cannot yet implement live selection.

## 2026-11-13 — Local demo OTP

- In Laravel `local` and `testing` environments, use a fixed development OTP, persist its keyed challenge through the normal expiry/attempt/one-use flow, skip Twilio, and return a backend notice to both clients. Keep account eligibility and phone-link checks intact.
- In every other environment, retain random OTP generation and configured SMS delivery. The demo path must never be enabled based on a client-supplied flag.

## 2026-11-13 — Indian phone OTP contract

- Normalize user entry to ten national digits in the clients and send the API value as `+91` plus those digits. All App and Website OTP request/verify/link FormRequests enforce the same Indian mobile pattern and return the shared backend validation message.
- After successful OTP request, hide phone/account-link inputs and show six accessible digit boxes. Support sequential entry, paste and backspace deletion from right to left; keep verification authoritative on the API.

## 2026-11-13 — Phone-only registration and managed cities (luvzy-backend)

- Registration requires a backend-issued OTP challenge, then name, active city ID, profile type and adult consent. Email, DOB and password are removed from App/Website signup UI.
- Keep App and Website auth controllers, FormRequests and city endpoints split. Share the challenge, city directory and registration services.
- City options come from active admin-managed rows. Seed important India cities and Kerala district centers; Kochi is the stable default and cannot be deactivated, renamed or moved.
- Preserve legacy `/api/v1/auth/register` compatibility. Phone-only accounts store a random hashed password and nullable email; verified phone values are written internally without broadening User mass assignment.

## 2026-11-13 — OTP-first registration proof (luvzy-backend)

- A valid phone enters the same OTP request/verify flow whether it is an existing or new number. Do not reveal account existence until OTP verification succeeds.
- Existing account verification authenticates normally. A verified unlinked number gets a registration-only token made from ten random decimal digits plus sixteen random alphanumeric characters.
- Persist only a keyed HMAC of the registration token; bind it to the phone fingerprint, client-specific login challenge and ten-minute expiry; cap token guesses at five; consume it atomically when creating the account. The registration UI submits that token and shows no OTP entry.

## 2026-11-13 — Admin city ordering

- Remove manual `sort_order` input. Assign new cities a rank above the current maximum so they appear first.
- Persist drag-and-drop ordering in the existing `cities.sort_order` column. Keep Kochi pinned first because it is the stable default city.
- Apply the same order to the admin list and active registration city directory; audit reorder operations under `cities.reordered`.

- City create/edit no longer asks for a reason. Audit records retain fixed action descriptions and changed values so removing the field does not remove audit coverage.

## 2026-11-13 — Admin city soft delete

- Soft-delete city rows with an additive `deleted_at` column. Keep existing profile foreign keys and city history; exclude trashed rows from city models and registration validation.
- Protect Kochi as the permanent default. Log deletion with before values and a fixed reason; require explicit confirmation in the admin UI.

## 2026-11-13 — Encrypted website signup coordinates

- **Area:** Website phone OTP registration and user profile storage.
- **Decision:** Website registration requires latitude, longitude and browser-reported accuracy; store values in nullable text columns with Laravel encrypted casts. Remove the website-only city API; preserve the app city API and existing city schema for app flows.
- **Rationale:** Replace city selection in website registration while limiting raw coordinate exposure from database reads.
- **Approved by:** User request.
- **Recorded by:** Codex.

## 2026-11-14 — Demo presence users

- Keep demo accounts local/testing only and use `.example.test` emails with random passwords.
- `presence_status` represents manual admin presence, not live activity. Use the existing `public/images/users/women` assets but copy them to private per-user storage paths because admin image delivery requires that path boundary.

## 2026-11-14 — Bootstrap admin seeder

- Read `ADMIN_MAIL` and `ADMIN_PASSWORD` through cached Laravel service config, validate before creating, and assign the seeded `super-admin` role.
- Use `firstOrCreate` so rerunning the seeder does not silently reset an existing administrator's password.
# 2026-11-14 — Admin dashboard uses stored records only

- **Area:** `/admin/dashboard` analytics and UI.
- **Decision:** Derive registration and wallet activity from the existing user and wallet ledger records; use existing permission-aware metrics for moderation, stories, withdrawals, wallet balances, and recent records. Do not present ledger adjustments as revenue or purchases. Mark payment, recognized revenue, and call/chat analytics unavailable until those events are persisted.
- **Rationale:** The schema has no payment attempt, revenue recognition, call, or chat session tables. Displaying generated values would misrepresent the current application state.
- **Approved by:** User request to remove static dashboard values.
- **Recorded by:** Codex.

# 2026-11-14 — Production session cookies default to secure

- **Area:** Laravel website authentication sessions.
- **Decision:** Default `SESSION_SECURE_COOKIE` to true when `APP_ENV=production`, while preserving an explicit environment override.
- **Rationale:** Production auth session cookies should not be sent over unencrypted HTTP by default.
- **Approved by:** User request for robust backend-connected authentication; security review identified the deployment-dependent default.
- **Recorded by:** Codex.

# 2026-11-15 — Dynamic Website Home API scope

- **Area:** Authenticated Website Home discovery, profile actions, community posts, stories, and presence.
- **Decision:** Source Home values and mutations from the Laravel Website API; require active, profile-complete adult eligibility for discovery/member actions; serve member media privately; cap story uploads per account and prune expired/unreferenced media while retaining story moderation records. Preserve Home empty state when no eligible backend data exists.
- **Rationale:** Client fixtures must not represent member listings or persisted interactions. Eligibility, visibility, validation, and data persistence belong to the backend.
- **Approved by:** User request to make Home fully dynamic and secure its endpoints.
- **Recorded by:** Codex.
- **Open policy:** Current age gate validates self-entered DOB. Independent age assurance requires user/product decision.

