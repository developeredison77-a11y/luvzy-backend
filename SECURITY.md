# Security and privacy design

## Current state

Admin login/reset, throttling, separate guard, permission middleware, configurable role templates, audit logging, user/report access boundaries, and wallet controls are implemented. Admin MFA, production deployment headers/cookie review, payment/chat/media providers, and several operational modules remain absent. Story moderation returns metadata only and never returns a media location or content body. Audit append-only protections are at the application layer; there is no external tamper-evident archive yet.

## Required controls

- Laravel session auth with session ID rotation after successful login, CSRF, logout invalidation, login throttling, generic credential errors, and password reset throttling. Production cookie/transport settings still require deployment verification.
- Separate admin authorization through explicit permissions/policies on every route and record; apply authorized query scope before pagination, counts, aggregates and exports.
- Dashboard domain aggregates are included only with the current administrator's corresponding `reports.review`, `stories.moderate`, `wallets.view`, or `withdrawals.review` permission. Aggregates omit report text, user identifiers, and wallet ownership.
- In-app notification draft routes require `notifications.templates.manage` on the server; seeded only to Super Admin. Create/update require a reason and audit record. Draft content is omitted from audit before/after values; no recipient selection, scheduling, or send route exists.
- Administrator role assignment is permission-bounded, blocks self-change, restricts Super Admin assignment to a Super Admin, and prevents downgrading the last active Super Admin. Only Super Admins can edit role grants; the Super Admin role keeps `admins.manage` and `dashboard.view`.
- Form Request allowlists and validated filter/sort/page-size parameters. Parameterized Eloquent queries only; no user-controlled SQL identifiers.
- Mandatory reason, actor, subject, result and safe before/after fields for sensitive changes; append-only audit service; never log passwords, tokens, bank credentials, payment secrets, or chat bodies.
- Least-privilege PII fields and distinct permissions for user-report evidence, user identity, and story-report evidence. Default GET payloads omit protected fields. Purpose-required POST access records actor, subject, purpose, and result in audit; purposes and sensitive before/after values are omitted from ordinary audit-list payloads. This is application-level access control, not an independent security review.
- Wallet adjustments use transactions, idempotency constraints, integer units, account row locks, immutable history, and audit. Purchase, earnings, withdrawal, and payout workflows remain unimplemented; approval must not be represented as fund transfer.
- Restrict uploads by content, size, storage and authorization before any media feature is connected.
- Production headers, secure cookies, queue access controls, secret management and operational monitoring must be confirmed in deployment configuration.

## Unresolved security decisions

Admin MFA/recovery; evidence access approval/retention; personal-data retention/deletion; KYC and payout provider; export scopes/watermark/rate limits; audit retention/tamper evidence; incident response and break-glass access.
