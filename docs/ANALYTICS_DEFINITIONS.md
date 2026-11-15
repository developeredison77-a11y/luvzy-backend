# Analytics definitions

Metrics below are database-backed where their source schema exists. Unsupported events remain honestly empty/zero; synthetic website fixtures are never an analytics source. The executive dashboard exposes registration counts/trends and permission-scoped moderation, story, wallet, and withdrawal aggregates. Wallet exposes unit balances and ledger-entry counts, not monetary revenue. No purchase, earnings, chat, call, or provider-delivery events are connected.

| Metric | Definition / event time | Source required | Status |
|---|---|---|---|
| Total registered users | Non-deleted accounts created by end of selected interval | User account table | Implemented on dashboard |
| New registrations | Accounts created in reporting interval | Account `created_at` | Implemented on dashboard by selected date range |
| User registration trend | New account rows grouped by account creation date; user module date window is bounded to 366 days | `users.created_at`, optionally filtered by account type | Implemented in users module |
| Profile field coverage | Count and share of matched users with a profile row and each stored field populated; scoped by the user list filters. Bio is counted as present after trimming whitespace. No mandatory-field checklist is implied. | `user_profiles.account_type`, `date_of_birth`, `city`, `occupation`, `bio` and matching `users` query | Implemented in users module; field coverage only, not a profile-completion score |
| Account-type distribution | Matched user rows grouped by stored account type; missing type is labeled `not_set` | `user_profiles.account_type` and matching `users` query | Implemented in users module |
| Story status distribution | Current active, expired-by-expiry-time, and removed story metadata counts, reused by the status chart; no view/reaction engagement is inferred | `stories.status`, `expires_at` | Implemented; source table currently has no connected product writer |
| Story report backlog | Story reports grouped by current stored review status | `story_reports.status` | Implemented; intake is not connected to a public product API |
| Story media-type distribution | Story metadata rows grouped by media type within the selected creation-date window in the configured application timezone; shares the grouped daily query with the creation trend | stories.created_at, stories.media_type | Implemented; not views, reach, or engagement |
| Story creation trend | Story metadata rows grouped by creation date in selected range using the configured application timezone | `stories.created_at` | Implemented; source table currently has no connected product writer |
| User report backlog | Reports grouped by stored status at query time | `user_reports.status` | Implemented on reports module |
| Dashboard unresolved reports | User and story report counts whose current status is neither `resolved` nor `dismissed`; high/urgent count uses the same states | `user_reports.status/priority`, `story_reports.status/priority` | Implemented; returned only with `reports.review` |
| Reports submitted in period | User and story report counts filtered by `created_at` inside the selected dashboard interval | `user_reports.created_at`, `story_reports.created_at` | Implemented; returned only with `reports.review` |
| Dashboard story status | Current active and unexpired, expired by `expires_at`, removed, and period-created counts | `stories.status`, `expires_at`, `created_at` | Implemented; returned only with `stories.moderate`; media is never queried |
| Wallet balances | Sum of current integer balance projections by asset/unit | `wallet_accounts` | Implemented; not revenue or cash liability accounting |
| Wallet activity | Count of immutable credit/debit ledger entries per day, asset and direction | `wallet_ledger_entries.created_at` | Implemented; counts, not coin/earnings totals |
| Dashboard wallet balances/activity | Balances stay grouped by asset and unit. Ledger credits/debits are entry counts in the selected interval; unlike units are not summed. | `wallet_accounts.balance_units`, `wallet_ledger_entries.direction/created_at` | Implemented; returned only with `wallets.view` |
| Withdrawal request counts/amounts | Count and sum requested integer paise grouped by current pending/approved/rejected status | `withdrawal_requests.amount_minor`, `status`, `requested_at` | Implemented; not payouts, settled funds, eligibility, or recognized revenue |
| Withdrawal activity trend | Count requests by request date and current status | `withdrawal_requests.requested_at`, `status` | Implemented; status is current state, not historical status at that date |
| Dashboard pending withdrawals | Current pending request count and requested minor-unit totals grouped by currency; selected-period request count uses `requested_at` | `withdrawal_requests.status`, `amount_minor`, `currency`, `requested_at` | Implemented; returned only with `withdrawals.review`; not settled payouts |
| Active users / DAU, WAU, MAU | Distinct authenticated users with an approved qualifying event in trailing 1/7/30 days | Auth/activity events plus approved event definition | Definition pending |
| Profile completion | Profiles meeting approved required-field checklist divided by eligible profiles | Profile fields/versioned checklist | Checklist pending; current field-coverage counts do not imply required fields |
| Retention | Cohort users with a qualifying event in a later interval divided by cohort size | Activity events and cohort/timezone policy | Definition pending |
| Interest acceptance | Accepted interests divided by eligible interest requests in interval | Persisted interest state transitions | No backend data |
| Chat engagement | Conversations/messages/activity counts; no message content | Conversation/message metadata | Messaging backend absent |
| Call success | Connected calls divided by attempts; duration uses call start/end event time | Provider-integrated call events | Provider absent |
| Gross transaction value | Verified captured purchase amounts by payment event time, before refunds | Payment provider transactions | Provider absent |
| Recognized revenue / platform fees | Finance-approved accounting definitions by recognition/settlement time | Settlements and approved fee rules | Policy/provider absent |
| Creator earnings | Immutable earning credits by earning event time, net/gross basis approved | Earning ledger | No records/policy |
| Pending withdrawals | Outstanding request amount by request state/time | Withdrawal state machine | No records/policy |
| Payouts completed | Verified provider settlements by settlement time, not admin approval time | Payout transaction/provider proof | Provider absent |
| Moderation backlog / resolution time | Open cases at interval end / time from submitted to resolved transitions | Moderation case history | No records/SLA |
| Notification delivery/engagement | Provider-confirmed delivery/read/click events only | Delivery and engagement callbacks | Provider/instrumentation absent |
| Notification draft counts | Stored in-app templates; created/updated counts use template timestamps in the selected interval | `notification_templates.channel`, `created_at`, `updated_at` | Implemented; delivery, recipient reach, and engagement remain unavailable |
| Coin package availability | Package records grouped as currently available, scheduled, past schedule, or disabled, using UTC date and inclusive availability bounds; scoped by search and package creation date range. The table availability filter narrows rows while the KPI breakdown retains the full search/date cohort. | `coin_packages.is_active`, `available_from`, `available_until`, `created_at` | Implemented; catalog state only, not sales |
| Coin package creation trend | Package records grouped by their creation date for the selected range and search term | `coin_packages.created_at` | Implemented; package configuration activity only |
| Coin package purchase performance | Verified orders, conversion, refunds, gross value, and package selection by transaction time | Verified purchase/order/payment/refund records | Unavailable; no purchase records or payment provider are connected |

Trend comparisons must compare equal duration windows and use a disclosed reporting timezone. Event, creation, approval, capture, and settlement timestamps must not be conflated. Query aggregation must be authorization-scoped before counts or exports.
