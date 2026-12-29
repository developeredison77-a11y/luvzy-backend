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
| `reports.child_safety.review` | ✓ | — | — | — | — | — |
| `conversations.view` | ✓ | Limited metadata | — | Limited metadata | Limited metadata | Aggregate |
| `conversations.evidence.view` | Restricted grant | — | — | — | Restricted grant | — |
| `calls.view` | ✓ | ✓ | ✓ | — | — | Aggregate |
| `payments.view` | ✓ | — | ✓ | — | — | — |
| `payments.refund` | ✓ | — | ✓ | — | — | — |
| `wallets.view` | ✓ | — | ✓ | — | — | Aggregate |
| `wallets.adjust` | ✓ | — | Optional dual control | — | — | — |
| `withdrawals.review` | ✓ | — | ✓ | — | — | Aggregate |
| `withdrawals.approve` | ✓ | — | ✓ | — | — | — |
| `withdrawals.execute` | ✓ | — | ✓ | — | — | — |
| `settings.update` | ✓ | — | Financial settings only by separately approved grant | — | Moderation thresholds only by grant | — |
| `notifications.templates.manage` | ✓ | — | — | — | — | — |
| `admins.manage` | ✓ | — | — | — | — | — |
| `audit_logs.view` | ✓ | — | Financial scope | — | Moderation scope | — |
| `exports.create` | ✓ | Approved scope | Approved scope | — | Approved scope | Aggregate only |

Before production: approve role names, permission semantics, subject scoping, emergency access, dual-control requirements, and periodic access review. Admins must not grant themselves privileges. Evidence access must capture case/purpose and actor in a protected audit trail.

Current implementation note: seeded role templates are configurable data. Administrator role assignment is available to `admins.manage` holders; grants cannot exceed the actor's own permission set, self-role changes are rejected, and only a Super Admin can assign the Super Admin role. The last active Super Admin cannot be downgraded. Super Admins can edit role permission grants with a mandatory reason; the Super Admin role must retain `admins.manage` and `dashboard.view`. Finance and moderation audit lists are separately scoped by the actor's domain permissions. User-report identity and evidence and story-report evidence are omitted from GET responses and can be retrieved only with their separate permission and a case-specific purpose; each access is audited. The CLI is the only account provisioner.

Withdrawal permissions (current implementation): `withdrawals.review` opens `/admin/withdrawals`. `withdrawals.approve` approves or rejects (`PATCH .../status`), shows bank details (`.../payout-details`), verifies payout accounts and manages earnings holds. `withdrawals.execute` records the payout: mark paid or failed (`PATCH /admin/withdrawals/{withdrawal}/settlement`), upload a payment proof (`POST .../payment-proofs`) and view or download proofs (`GET .../payment-proofs/{proof}` and `/download`); these also need `withdrawals.review` and a recent MFA check. Seeded role templates give `execute` to Super Admin and Finance Manager; custom roles must be granted it.

Bank Account Submissions (current implementation): `withdrawals.review` together with `withdrawals.approve`, plus a recent MFA check, opens `GET /admin/payout-accounts` (list) and `GET /admin/payout-accounts/{payoutAccount}` (detail). Both show full, unmasked bank details, are sent `no-store`, are rate limited (60 per minute) and are audited (`payout_accounts.list_viewed`, `payout_accounts.viewed`) with ids only. Deleted hosts are left out of the pending tab. The sidebar link is shown with `withdrawals.review`; both seeded roles that hold it also hold `approve`. The host phone number also needs `users.contact.view`. Verifying or withdrawing verification uses the existing `PATCH /admin/users/{user}/payout-account/verification`.

Chat Monitoring permissions (current implementation): `conversations.view` opens the Chat Monitoring list and conversation detail with metadata only (participants, status, timestamps, filters, stats). It is seeded to Super Admin, Operations, Customer Support and Content Moderator. `conversations.evidence.view` (seeded to Super Admin only) additionally unlocks message previews, message pages, per-conversation search and report snapshots, and only with a recent MFA confirmation (10 minutes). Report lists and the per-message reported flag need `reports.review`; block direction needs it too. Reporter and reported user ids need `reports.identities.view`, which is documented but not seeded, so it is hidden from everyone until a role is granted it. Message views and searches are audited. The module is read-only.

Child safety reports (current implementation): reports in the categories `minor_involved`, `child_exploitation`, `csam` and `grooming_solicitation` are sensitive. `reports.child_safety.review` (seeded to Super Admin only) opens `/admin/child-safety-reports`; opening or changing a report (status, escalation, legal hold) also needs a recent MFA check. The list, views and changes are audited as `child_safety.*` with ids, statuses and flags only. Sensitive reports never appear in the ordinary report queues, dashboard counts, navigation badges or Chat Monitoring. A sensitive story report hides the story from members at once; while it is open or under review the story and its media cannot be deleted, and only admins with this permission can open the story, its media, or show it again. Resolving or dismissing it in the child safety queue ends that protection. A legal hold (set by a reviewer, or automatically on escalation or authority report) keeps the linked story from being purged until a reviewer releases it. Reviewers get a realtime alert (`Admin.ChildSafetyReports`: report id, category and time only).

Story moderation permissions (current implementation): `stories.view` opens the Admin Stories list and detail pages (soft-deleted stories included). `stories.remove` is additionally required to hide/show a story (`PATCH /admin/stories/{story}/visibility`), soft-delete it (`DELETE /admin/stories/{story}`, reason of 10-1000 characters required), remove a comment, and remove a pending/approved story. Each action is audited (`stories.hidden`, `stories.shown`, `stories.deleted`, `stories.comment_removed`, `stories.removed`). `stories.approve` / `stories.reject` only apply to legacy `pending` stories; new member stories are published instantly.

App Settings permissions (current implementation): `app_settings.view` opens `/admin/app-settings`; `app_settings.manage` saves its four sections (app version, app migration, maintenance, website banner), each with a required reason, `throttle:10,1` and a recent MFA check. Both are seeded to Super Admin only. Saves are audited as `app_settings.<section>_updated` with before and after values.
