# Admin analytics: current data sources and blockers

The dashboard reuses the authenticated Inertia route at `/admin/dashboard`. It does not add public or mobile API routes. All figures below must remain permission-scoped under the existing `dashboard.view`, `reports.review`, `stories.moderate`, `wallets.view`, and `withdrawals.review` permissions.

## Metrics supported by persisted records

| Metric | Source and meaning | Limitation |
|---|---|---|
| Registered users and new registrations | `users` count and `created_at` | New-registration trend follows the selected reporting range and timezone. |
| Active/suspended accounts | `users.status` | Account status is not app activity, retention, or online presence. |
| Wallet balances | `wallet_accounts.balance_units`, grouped by asset and unit | Point-in-time balances; no INR value is inferred. |
| Wallet ledger entries | Immutable `wallet_ledger_entries`, grouped by direction, asset, unit, and event time | Credits/debits are generic ledger facts. `reference_type` and `reason` do not establish purchases, promotional coins, call/chat consumption, creator earnings, or revenue. |
| Withdrawals | `withdrawal_requests` current status, request date, amount, and currency | Only pending/approved/rejected review states exist. Approval is not payout settlement. No complete bank details are needed for dashboard aggregates. |
| Safety reports | `user_reports`, `story_reports`, their statuses/priorities and status histories | Backlog is current; created counts are period-scoped. No SLA threshold is defined for overdue status. |
| Story operations | `stories.status`, `expires_at`, and `created_at` | Views, reach, and engagement events are not stored. |

## Unavailable until a real event source and business rules exist

- Payment attempts, successful collections, package purchases, refunds, chargebacks, gateway fees, webhooks, and reconciliation results.
- Revenue recognition, platform/creator share, taxes, costs, and profit. No coin-to-INR conversion or commission rate is approved; package catalog prices are not purchase records.
- Audio/video call and paid-chat sessions, billing events, connected/billable durations, terminations, or call participants.
- Payout execution and settlement references. Withdrawal approval is only a review decision.
- Paying users, purchase frequency/conversion, spending cohorts, creator earnings/leaderboards, paid/promo coin split, and coin utilization by product feature.
- Online presence, active/retained users, sessions as verified activity, and user activity cohorts.
- Story views and delivery/provider health for notifications.

Do not add financial values to the dashboard until the originating workflow writes auditable, idempotent event records with UTC event timestamps and explicit currency/asset semantics. Design any future revenue and liability postings with finance owners before applying a split or recognition rule.

## Reporting behavior

- Default period: rolling last 30 local calendar dates, including today. Presets and custom dates use the selected reporting timezone; database timestamp predicates are converted to UTC.
- Hourly, daily, weekly, and monthly aggregation is applied only to time-series sources. Point-in-time balances and current open queues remain current.
- Previous-period comparisons cover the immediately preceding interval of the same length. A percentage is omitted when the prior value is zero.
- Payment-status filtering remains disabled until payment attempts and outcomes are persisted.
