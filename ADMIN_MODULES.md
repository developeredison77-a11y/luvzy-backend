# Admin modules and requirements traceability

Source reviewed: completed LUVZY website `README.md`, `ARCHITECTURE.md`, `PROTOTYPE_PARITY.md`, `API_INTEGRATION_PLAN.md`; both v23 HTML prototypes; existing backend migrations/schema; Zaria admin code (architecture reference only).

## Confirmed by LUVZY prototype or existing client code

| Workflow/entity | Confirmed behavior | Admin implication / current evidence |
|---|---|---|
| Account onboarding | Landing/welcome, mobile number sign-in, demo OTP, registration, adult DOB validation, profile setup and consent | Account/profile operations are product concepts. Demo OTP `123456` is local only; no backend auth behavior is confirmed. |
| Account types | `boy` and `girl`; local app can switch profile role | Role-based product behavior exists in demo; operational account taxonomy and verification are unconfirmed. |
| Profiles/discovery | Home, discovery, explore/search/city/interests, detail, likes/interests, matches, profile edit and visibility setting | User/profile lists and discovery metrics are relevant. No visibility manipulation policy is specified. |
| Stories | Story view/reaction/comment and session-local media selection; parity notes identify missing view tracking and some interactions | Story metadata moderation is relevant; private media storage/provider and retention are absent. |
| Chat | Local conversations and messages | Conversation metadata only for normal admins. No server messaging; no global message-body access. |
| Calls | Timed local call simulation, history, missed/completed state, simulated coin deduction and earnings | Call records/finance reconciliation are future backend concepts; no live call integration. |
| Wallet/packages | Local wallet coin balance and four demo packages (100/₹20, 300/₹50, 700/₹100, 1600/₹200) | Examples are mock data only. No purchase provider or real transaction evidence. |
| Earnings/withdrawals | Local sample earnings; demo withdrawal eligibility requires 18+, ₹500, and no pending request; request deducts a demo conversion amount | Prototype rules are not production financial policy. Real payout, commission, taxes, and conversion are absent. |
| Safety | Local block/report flows and safety center | Reports and restrictions are product concepts; evidence taxonomy, case states, retention, and appeals are undefined. |
| Notifications/settings/help | Local notifications and settings toggles; FAQ | No delivery provider or actual delivery/engagement measurements. |
| Demo limitations | No API, real SMS, payment processor, remote messaging, live call service, or cash transfer | Never show demo or fabricated business activity as real analytics. |

## Explicit administration requirements from user brief

| Module | Required admin capability | Initial access/data boundary |
|---|---|---|
| Admin identity | Login, reset, throttling, audit, configurable roles and granular permissions | Server authorization; no production default password; MFA-ready, policy pending. |
| Dashboard | KPIs, trends, date filters, comparisons, drill-downs and authorized exports | Real registration data plus persisted moderation/story/wallet/withdrawal summaries, each gated by its module permission; truthful empty state. Comparisons/export remain incomplete. |
| Users/profiles | Search/filter/sort/paginate, detail, status/restriction history, verification and activity summaries | Minimize PII; sensitive fields gated. Mutations need reason and audit. |
| Stories | Approval queue (every new story is pending until an admin approves or rejects it; expiry starts at approval; sidebar pending badge), list/status/owner/time/views/reactions/reports and moderation | Metadata moderation only; removal is reasoned. Media/content is not exposed; story report records are metadata only. |
| Chat | Conversation metadata, participant info, reports/flags, case/action history | Message body withheld by default; specific evidence privilege, purpose, and audit required. |
| Calls | History/status/participants/duration, failures, billing/earning reconciliation | No claim of live provider integration. |
| Packages/purchases | Package management, price/coin history, order state and metrics | Keep historical purchase snapshots; no fake successful payments. |
| Wallet/earnings | Authorized balances and immutable history; safe adjustment/reconciliation | No direct balance editing; adjustment reason, idempotency, transaction and concurrency controls. |
| Withdrawals | Request review, validated transitions, rejection reasons, payout reference/reconciliation | Approval distinct from transfer execution; no duplicate execution; provider absent. |
| Moderation | Reports/cases, assignment, priority, action history, restrictions, appeals-ready records | User and story report review with reasoned state transitions; story evidence/identity access is separately permissioned, purpose-captured and audited. No message or media evidence is served. Final categories/SLA/appeal policy pending. |
| Campaigns & Templates (`/admin/notification-templates`) | 40 editable templates; create, edit, duplicate, enable/disable, delete; preview; manual or scheduled campaigns to individuals, all, boys, girls, verified, unverified, active or inactive members; status, history and delivery/failure/open/click counts | Permission `notifications.templates.manage` (Super Admin by default). Campaigns are transactional only for System templates. Promotional sends honour the member's offers switch, quiet hours, frequency cap and dedupe. Push uses FCM and needs `FCM_ENABLED=true` (see `docs/notifications-and-customer-auth.md`). |
| Automatic Notifications (`/admin/notifications/automatic`) | Global master on/off, per-type switch for boys/girls, per-user override and effective-settings view, and recent activity for the 6 automatic types (New Message, Incoming Call, Missed Call, Purchase Success, Withdrawal Update, Account Verification) | Permission `notifications.automatic.manage`; writes need recent MFA step-up. Only these 6 fire from real events. Master off always wins. Incoming-call switches gate only the incoming push, never the call or the in-app ring. |
| Settings/audit | Typed settings, effect on future activity, sensitive change reason and audit search | Critical finance changes restricted; log redaction and retention defined before production. |

## Proposed operational enhancements requiring business decisions

- Admin role names and exact permission matrix (suggested roles in `RBAC_MATRIX.md` are a draft).
- MFA, admin recovery and break-glass policies; login identity provider.
- Account suspension/reactivation states, reasons, user notice, appeal and retention.
- Profile approval, featured placement, discovery controls, moderation thresholds.
- Report categories, evidence policy, moderator workload/SLA, case escalation and appeal.
- Whether/how private chat evidence may be accessed, who approves it, purpose capture, and retention.
- Financial units and conversions; price/tax/refund/recognition; commission; creator eligibility; negative balance treatment.
- Withdrawal KYC/threshold, hold, approval separation, provider, retry/reversal and reconciliation policy.
- Notification consent, channels/providers, delivery/engagement instrumentation, approvals and retention.
- Active-user and retention KPI event definitions; report timezone and export controls.
- Record retention/deletion and privacy rights across users, media, messages, reports and audit events.

## Delivery status (2026-11-10)

| Module | Status | Implemented boundary |
|---|---|---|
| Admin access / dashboard | Partial | Separate guard, reset, throttling, configurable templates, audit, registration metrics, and module-permission-scoped moderation/story/wallet/withdrawal aggregates; guarded role assignment and Super Admin permission editor; no MFA |
| Users / profiles | Partial | Search/filter/detail/status history; profile/contact fields permission-gated; filtered aggregate profile field coverage without a completion score; minimized 5,000-row CSV export requires export permission and an audited reason; no full verification/discovery tooling |
| User reports | Partial | User-target reports, reasoned status history; GET omits report identity and evidence. Separate purpose-required POST access requires `reports.identities.view` or `reports.evidence.view` and is audited; private report text is not present in default list/detail payloads. No chat/call case intake, assignments or appeals. |
| Coin packages | Partial | Reasoned create/update and integer paise; allowlisted sorting, search/current-availability/date filters, availability breakdown and creation trend from stored package terms; no purchases/refunds/payment integration |
| Gift management | Partial | Shared in-call gift catalog (`/admin/gift-catalog`, `gifts.view` read, `gifts.settings.manage` write + recent MFA): create/edit/remove, coin price 1..100000, active flag, image upload, drag-and-drop order, reasoned audit rows (`gifts.catalog.*`). A gift in call history is deactivated, never deleted; edits apply to future gifts only (call gifts freeze name, image and coins). Daily caps stay on the Gift Transactions page. |
| Accounts analytics | Partial | Read-only provider spend/usage page (`/admin/accounts-analytics`): Agora usage, Razorpay payments, APITxT SMS. `accounts_analytics.view` read, `.sync` Sync Now and alert acknowledge, `.manage` settings (recent MFA), CSV export needs `exports.create` + recent MFA + reason. Pages read only local snapshots; syncs run as queued jobs (`accounts-analytics:sync`). Runbook: `docs/accounts-analytics.md`. |
| Wallet ledger | Partial | Integer balances, immutable entries, transaction/row-lock/idempotent adjustments and reconciliation; no purchase/earning posting adapter |
| Withdrawals | Review-only | Pending/approved/rejected state, reasoned locked transitions and audit; no request-submission API, eligibility rules, payout execution, or provider settlement |
| Audit log browser | Partial | Scoped safe-field list with finance-only event scope for finance role; sensitive before/after and reasons omitted |
| Stories / story reports | Partial | Additive metadata/status/history and story-report tables; metadata-only listing/detail, expiry/creation trends, accessible allowlisted table sorting with query preservation, and reasoned removal; report state transitions require reason and are audited. Evidence and identity are not served. No private media, restoration, report-submission integration, views or reactions. |
| Campaigns & Templates | Partial | Templates, campaigns, FCM push plus inbox delivery and delivery/engagement statistics are implemented. Real-device FCM, Android permission flow and iOS push are not yet verified (see `docs/ai/verification.md`). Delivery is never reported as `delivered`. |
| Automatic Notifications | Implemented | Global master, per-type and per-audience switches, per-user overrides and the activity view are implemented and enforced server-side. Turning off the incoming-call push does not hide girls; their closed-app calls end as missed and never count toward auto-offline (see `docs/ai/decisions.md`, 2026-12-12). |
| Chat monitoring | Partial | Read-only conversation list/detail, message viewer, per-conversation search and stats (`/admin/chat-monitoring`). See Chat Monitoring below. No moderation actions on chats, no case intake, no appeals. |
| Calls, settings | Not implemented | Client prototypes only; server/provider contracts absent |

### Chat Monitoring (read-only)

- **Purpose:** support and trust-and-safety visibility into member conversations. Sidebar: Communication > Chat Monitoring.
- **Routes** (all `GET`, `admin.no-store`, prefix `/admin/chat-monitoring`):
  - `/` and `/{conversation}`: `conversations.view`. Throttle 60/min (`admin-chatmon-pages`).
  - `/{conversation}/messages`: plus `conversations.evidence.view` and `admin.mfa.recent`. Throttle 120/min (`admin-chatmon-messages`).
  - `/{conversation}/messages/search`: same as messages. Throttle 30/min (`admin-chatmon-search`).
- **Permissions:**
  - `conversations.view`: conversation list and metadata (participants, status, timestamps, filters, stats).
  - `conversations.evidence.view` plus MFA confirmed within 10 minutes: message previews, messages, search and report snapshots.
  - `reports.review`: report lists, per-message reported flag and block direction.
  - `reports.identities.view`: reporter and reported ids. Documented but not seeded, so currently no admin has it.
- **Read-only guarantee:** the module only reads. It never calls `ChatMessagingService`, never sets `read_at` or `delivered_at`, never touches conversation timestamps, and dispatches no events, broadcasts, notifications or jobs.
- **Audit:** `conversations.viewed` on every detail view, `conversations.messages_viewed` and `conversations.messages_searched` (at most once per 10 minutes per admin and conversation; no message text or search terms recorded), and `conversations.previews_viewed`.
- **Scope limits:** chat is text only (no attachments, no soft-deleted messages). Deleted-message content exists only in report snapshots. There is no suspicious-activity signal.

The relevant code and current verification are summarized in [implementation progress](docs/IMPLEMENTATION_PROGRESS.md). Prototype client workflows must not be represented as existing server functionality.
