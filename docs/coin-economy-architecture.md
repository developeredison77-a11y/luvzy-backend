# Coin economy and revenue architecture

## Existing sources

- Coin packages store `coin_amount`, `bonus_coins`, and package price as integer minor currency units. Package editing is prospective, but no purchase rows or provider checkout are implemented.
- Wallets store integer asset units. `WalletLedgerService` provides transactional, row-locked, idempotent admin adjustments and immutable ledger entries; it does not post purchases, calls, chat consumption, or host earnings.
- Host calling prices and plan commission live in `host_call_plans`; selection history snapshots plan prices and commission. No server call/chat lifecycle consumes these snapshots.
- Withdrawals store review requests and decisions. They do not represent completed payouts.
- Admin audit logs and RBAC already exist. Dashboard analytics explicitly report payments, revenue recognition, call/chat billing, settlements, and profit as unavailable.
- No Razorpay, Agora, Reverb, provider webhook, invoice usage, or payment/refund integration was found in the backend, website, or app workspaces. The website and app wallet flows are labeled demo-only.
- User-level rates were removed from runtime pricing resolution in the prior Host Call Plan migration work. The guarded destructive column migration remains unapplied; legacy pricing reporting and temporary plan-derived audio/video response aliases remain until client rollout and data review.

## Safe additions in this change

- Effective-dated append-only setting revisions for INR per coin, gateway assumptions, tax policy, host commission default, settlement threshold, and optional provider cost assumptions.
- One settings service for version lookup and a separate integer-minor-unit `RevenueCalculationService` for estimates.
- An admin page protected by `coin_revenue.manage`, a server-side preview endpoint, and audited shared operating-expense records.
- Agora assumptions are intentionally unseeded. Actual revenue, provider fees/usage, host earnings, and profit remain unavailable until real purchase, refund, interaction, provider reconciliation, and payout events are integrated.

## Financial boundaries

- Coin-to-INR conversion is an estimate and is not treated as realized revenue. Existing coin balances are not revalued.
- Gateway charges are planning assumptions unless reconciled provider fee records become available.
- Commission and net contribution are withheld in the preview when required tax, gateway, or provider-cost inputs are missing.
- Shared operating expenses do not reduce host commission. No preview creates wallet, ledger, purchase, earnings, or settlement records.
