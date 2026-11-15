# LUVZY administration architecture

## Current state

The existing application is Laravel 12.71 with PHP 8.4. The configured MySQL 8.0.33 database is `luvzy_db`; MySQL connections use `DB_TIMEZONE` (default `+00:00`) to align timestamp reads and date aggregation with the app's UTC reporting timezone. Nine additive admin/domain migrations are applied alongside the three original framework migrations; they cover admin access/audit, profiles/status, user and story reports, stories, coin packages, wallet/ledger, withdrawals, and in-app notification drafts. The completed LUVZY website and v23 prototypes are browser-local demonstrations with simulated data and no connected backend/provider.

## Implemented request flow

- Admin routes are isolated under `/admin`, authenticate with the `admin` session guard, and apply permission middleware to module routes. Public users use the separate `web` guard.
- Form Requests authorize the current admin and validate request fields, date windows, filter values, sort keys, and page sizes. Controllers build Eloquent queries and serialize minimized Inertia props.
- Domain services hold multi-record status, wallet, package, notification-draft, and audit workflows. Sensitive writes use database transactions; financial adjustments and withdrawal review lock the relevant rows.
- Inertia React pages use the shared admin layout and Tailwind; Recharts renders database-backed registration/story trends. There is no React component test or lint script configured yet.
- Laravel Policies, API Resources, queue-backed notification delivery, campaign scheduling, purchase settlement, earnings posting, payout execution, chat/call storage, and product API writers are not implemented.

## Target boundaries

- `Admin\` HTTP controllers, Form Requests, and Inertia pages own admin presentation and authorization. Add Policies or API Resources when a reusable object/API boundary is introduced; current admin route access is enforced by permission middleware and request authorization.
- Domain services own workflows that may later be reused by public APIs; controllers do not duplicate business rules.
- Form Requests validate allowlisted filters and sort keys; controller query builders apply module authorization at the route boundary before aggregates/pagination and preserve URL state. Extract query objects when filters are shared or materially more complex.
- Finance uses integer minor currency units and integer coin units, immutable ledger entries, idempotency keys, row locks/transactions, and explicit state transitions.
- Audit records are append-only through application interfaces, contain redacted metadata, and never contain credentials or private message bodies.
- Analytics uses aggregates over real stored events/transactions. The first versions query indexed tables; cached/scheduled snapshots are introduced only when measured volume justifies them.
- Queued notification and payout interfaces remain adapters/contracts until a real provider and operational policy are approved.

## Initial module boundaries

1. Admin identity, configurable RBAC templates, login controls, and audit.
2. Registration dashboard and user/account administration.
3. User safety reports and moderated status transitions.
4. Story/profile metadata moderation.
5. Calls and conversation metadata; private evidence access is distinct and audited.
6. Coin package configuration; purchase records are not yet connected to a provider.
7. Wallet ledger and read-only reconciliation; withdrawal review records decisions only and is not a payout integration.
8. In-app notification copy drafts. Campaigns, delivery, and settings remain pending provider and business-policy decisions.
9. Shared list filters, exports, analytics definitions, and API service contracts.

## Decisions

Use Laravel session authentication for the admin surface, permission middleware/Form Request authorization, Inertia React, and the installed Recharts package. Role/permission storage is application-owned and configurable; production admin bootstrap must be an operator-controlled command/flow, not a known default credential. Avoid repositories for simple Eloquent reads; keep query objects for reusable complex filtering. See `ADMIN_MODULES.md`, `docs/RBAC_MATRIX.md`, `DATABASE_DESIGN.md`, and `docs/ai/decisions.md`.

## Delivery sequence

Requirements and policy inventory → admin identity/RBAC/audit → shared admin UI and genuine dashboard → user/safety modules → package configuration and wallet ledger → remaining domain modules and analytics → integration adapters → security, accessibility, responsive and independent verification.

Every domain migration is additive and reviewed against the existing schema before execution. No destructive database operation is permitted.
