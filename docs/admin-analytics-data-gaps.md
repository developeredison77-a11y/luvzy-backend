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

## Metrics now supported by purchase, call and ledger records (2026-11-19)

| Metric | Source and meaning | Limitation |
|---|---|---|
| Paid purchases, gross collected, coins sold | `coin_purchases` in credited statuses (`paid`, `partially_refunded`, `refunded`), by `paid_at`, grouped by currency in integer minor units | Gross collections, not recognized revenue. No gateway fees, taxes or settlement reconciliation. |
| Refunds and coin clawback | `refunded_minor`, `coins_clawed_back`, `clawback_shortfall` of purchases paid in the range (cohort basis) | Refunds have no own timestamp, so they are attributed to the purchase's payment date. Applied only after the `refund.processed` webhook. |
| Calls, billed minutes, coins charged, host earnings | `call_sessions` by `created_at` | Platform-measured minutes, not Agora provider usage or invoices. |
| Coins consumed by calls and chat extensions, host earnings accrued | Wallet ledger entries with reference types `call_minute`, `chat_message_allowance`, `call_minute_earning`, `chat_extension_earning`, by posting time | Earnings are accrued host share, not payout execution. |

Visibility is permission-scoped: `payments.view` (purchases), `calls.view` (calls), `wallets.view` (ledger usage).

## Unavailable until a real event source and business rules exist

- Chargebacks, gateway fees, Razorpay settlement and reconciliation results (purchases, refunds and webhooks are stored; see above).
- Revenue recognition, platform/creator share, taxes, costs, and profit. No coin-to-INR conversion or commission rate is approved; package catalog prices are not purchase records.
- Agora provider usage/invoices and paid-chat session durations (call sessions and per-minute billing are stored; see above).
- Payout execution and settlement references. Withdrawal approval is only a review decision.
- Paying users, purchase frequency/conversion, spending cohorts, creator earnings/leaderboards, paid/promo coin split, and coin utilization by product feature.
- Online presence, active/retained users, sessions as verified activity, and user activity cohorts.
- Story views and delivery/provider health for notifications.

Do not add financial values to the dashboard until the originating workflow writes auditable, idempotent event records with UTC event timestamps and explicit currency/asset semantics. Design any future revenue and liability postings with finance owners before applying a split or recognition rule.

## Reporting behavior

- Default period: rolling last 30 local calendar dates, including today. Presets and custom dates use the selected reporting timezone; database timestamp predicates are converted to UTC.
- Hourly, daily, weekly, and monthly aggregation is applied only to time-series sources. Point-in-time balances and current open queues remain current.
- Previous-period comparisons cover the immediately preceding interval of the same length. A percentage is omitted when the prior value is zero.
- Payment-status filtering remains disabled on the dashboard; use the Coin Purchases page (`/admin/payments`) to filter by purchase status.
