# Database design

## Existing database baseline

Inspection on 2026-11-10 confirmed the configured database is MySQL 8.0.33, schema `luvzy_db`. The existing Laravel schema was preserved. Additive migrations provide admin identities/RBAC/audit, user profile and status histories, user reports and transition history, coin packages, wallet accounts and immutable ledger entries, withdrawal review history, story metadata/moderation history, story reports with reasoned review history, and in-app notification template drafts. `database/database.sqlite` exists but is not the configured DB. No database reset/recreation was run.

## Design rules

- New schema is additive; existing user identity schema must be reconciled with the eventual client API contract before changing it.
- Use integer minor units for INR (e.g. paise), integer coin units unless approved precision says otherwise; never floating point.
- Store purchase-time package snapshots and currency/coin values on financial records. Configuration edits apply only to future operations.
- Wallet and earning balances derive from immutable, append-only ledger entries; any cached balance is a concurrency-controlled projection, reconciled against ledger.
- Financial operations require unique idempotency keys, database transactions, row locking where supported, explicit actor/reference/reason, and constrained state transitions.
- Index foreign keys, common status/date filters, and composite access paths based on actual query plans. Avoid premature aggregate tables.
- Store timestamps in UTC; reporting timezone is an unresolved business choice. Avoid treating `created_at` as settlement or event time without defined semantics.
- Minimize PII and evidence; encrypt/protect secrets outside general admin views. Retention and deletion schedules are pending policy decisions.

## Candidate schema, staged after requirements approval

1. `admin_roles`, `admin_permissions`, role-permission and user-role pivots, plus `admin_audit_logs`.
2. User profile/account extension only after API identity contract is confirmed; `user_status_histories` for audited restrictions.
3. `user_reports` and moderation cases/actions with reportable subject references, reason/category, severity, assignment and resolution history.
4. `stories` and `story_status_histories` store metadata and reasoned moderation history only. `story_reports` stores report metadata and reasoned status history. No content/media object location, reactions, views or report evidence is stored.
5. Call/conversation metadata only with defined integration contracts; private message bodies are not an admin read model.
6. Coin packages, purchase orders and payment transaction records with immutable snapshots; payment provider state must be independently verifiable.
6a. Gift catalog (`gifts`: code, name, coin_price, image_path, is_active, display_order) and the gift snapshot on `call_gifts` / `call_gift_requests` (`gift_id` nullable FK restrictOnDelete, `gift_name`, `gift_image_path`; `coins` stays the charged amount). Legacy rows keep null snapshots.
7. Wallets/ledger and earning accounts/entries with exact integer units, unique external references and idempotency constraints.
8. Withdrawal requests and payout attempts with approval/execution distinction, state-transition audit and provider reference.
9. Typed application settings and change history. Additive `notification_templates` holds only in-app title/message drafts and actor references; no audience, schedule, delivery, or campaign state is stored until consent and provider contracts are approved.

Applied financial schema covers package configuration, wallet account/ledger, and withdrawal review requests/history. It does not imply purchases, earnings, request submission, or payout transfer are implemented. Wallet/user and withdrawal/user deletion set references to null so financial history is retained. Coin amounts and INR paise use integer types; package edits are prospective because no purchase snapshots exist yet. Withdrawal status is limited to pending/approved/rejected; review is not payout settlement. Migrations were reviewed with MySQL `migrate --pretend`; tests use isolated SQLite in-memory migrations.


## Chat monitoring index

Migration `2026_12_17_000006_add_chat_monitoring_activity_index` adds the additive index `chat_conversations_activity_idx` on `chat_conversations (updated_at, id)`. It lets the admin Chat Monitoring list page by last activity without a filesort. The migration `down()` drops it. No other schema changed for Chat Monitoring; messages use the existing `chat_messages` primary key and its `conversation_id` access.

## Story moderation

`stories` stores owner ID, media type/size metadata, status and expiry only. It stores no media URL, object key, content body, views or reactions. `story_status_histories` keeps reasoned administrator transitions and preserves a nullable actor reference. User and story deletes are restricted until retention and privacy deletion policies are approved; removed stories are not restored by the admin UI.
