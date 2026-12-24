# Draft RBAC matrix

This is an initial proposal, not an approved production policy. Roles must be configurable. Route and object access will be enforced server-side; navigation visibility is only a convenience.

| Permission | Super Admin | Operations | Finance | Support | Moderator | Analytics |
|---|---:|---:|---:|---:|---:|---:|
| `dashboard.view` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `users.view` | ✓ | ✓ | Limited | ✓ | Limited | Aggregate |
| `users.update` | ✓ | ✓ | — | Limited | — | — |
| `users.suspend` | ✓ | ✓ | — | — | Limited | — |
| `accounts_analytics.view` / `.sync` / `.manage` | ✓ | — | ✓ | — | — | — |
| `stories.moderate` | ✓ | — | — | — | ✓ | — |
| `stories.remove` | ✓ | — | — | — | ✓ | — |
| `reports.review` | ✓ | ✓ | — | Limited | ✓ | — |
| `reports.evidence.view` | ✓ | — | — | — | — | — |
| `reports.identities.view` | ✓ | — | — | — | — | — |
| `conversations.view` | ✓ | Limited metadata | — | Limited metadata | Limited metadata | Aggregate |
| `conversations.evidence.view` | Restricted grant | — | — | — | Restricted grant | — |
| `calls.view` | ✓ | ✓ | ✓ | — | — | Aggregate |
| `payments.view` | ✓ | — | ✓ | — | — | — |
| `payments.refund` | ✓ | — | ✓ | — | — | — |
| `wallets.view` | ✓ | — | ✓ | — | — | Aggregate |
| `wallets.adjust` | ✓ | — | Optional dual control | — | — | — |
| `withdrawals.review` | ✓ | — | ✓ | — | — | Aggregate |
| `withdrawals.approve` | ✓ | — | ✓ | — | — | — |
| `withdrawals.execute` | Separate grant/policy | — | Separate executor | — | — | — |
| `settings.update` | ✓ | — | Financial settings only by separately approved grant | — | Moderation thresholds only by grant | — |
| `notifications.templates.manage` | ✓ | — | — | — | — | — |
| `admins.manage` | ✓ | — | — | — | — | — |
| `audit_logs.view` | ✓ | — | Financial scope | — | Moderation scope | — |
| `exports.create` | ✓ | Approved scope | Approved scope | — | Approved scope | Aggregate only |

Before production: approve role names, permission semantics, subject scoping, emergency access, dual-control requirements, and periodic access review. Admins must not grant themselves privileges. Evidence access must capture case/purpose and actor in a protected audit trail.

Current implementation note: seeded role templates are configurable data. Administrator role assignment is available to `admins.manage` holders; grants cannot exceed the actor's own permission set, self-role changes are rejected, and only a Super Admin can assign the Super Admin role. The last active Super Admin cannot be downgraded. Super Admins can edit role permission grants with a mandatory reason; the Super Admin role must retain `admins.manage` and `dashboard.view`. Finance and moderation audit lists are separately scoped by the actor's domain permissions. User-report identity and evidence and story-report evidence are omitted from GET responses and can be retrieved only with their separate permission and a case-specific purpose; each access is audited. The CLI is the only account provisioner.

Chat Monitoring permissions (current implementation): `conversations.view` opens the Chat Monitoring list and conversation detail with metadata only (participants, status, timestamps, filters, stats). It is seeded to Super Admin, Operations, Customer Support and Content Moderator. `conversations.evidence.view` (seeded to Super Admin only) additionally unlocks message previews, message pages, per-conversation search and report snapshots, and only with a recent MFA confirmation (10 minutes). Report lists and the per-message reported flag need `reports.review`; block direction needs it too. Reporter and reported user ids need `reports.identities.view`, which is documented but not seeded, so it is hidden from everyone until a role is granted it. Message views and searches are audited. The module is read-only.

Story moderation permissions (current implementation): `stories.view` opens the Admin Stories list and detail pages (soft-deleted stories included). `stories.remove` is additionally required to hide/show a story (`PATCH /admin/stories/{story}/visibility`), soft-delete it (`DELETE /admin/stories/{story}`, reason of 10-1000 characters required), remove a comment, and remove a pending/approved story. Each action is audited (`stories.hidden`, `stories.shown`, `stories.deleted`, `stories.comment_removed`, `stories.removed`). `stories.approve` / `stories.reject` only apply to legacy `pending` stories; new member stories are published instantly.

App Settings permissions (current implementation): `app_settings.view` opens `/admin/app-settings`; `app_settings.manage` saves its four sections (app version, app migration, maintenance, website banner), each with a required reason, `throttle:10,1` and a recent MFA check. Both are seeded to Super Admin only. Saves are audited as `app_settings.<section>_updated` with before and after values.
