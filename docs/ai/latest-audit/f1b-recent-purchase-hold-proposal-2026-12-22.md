# F1-b: holding host earnings funded by recently purchased coins (proposal only, 2026-12-22)

**NOT IMPLEMENTED — EXPLICITLY NOT APPROVED.** The instant-withdrawal rule is unchanged. No hold, delay, withdrawal restriction or automatic payout rule was added. No ledger record was changed. This document audits the exposure and proposes a design for a later owner decision.

## 1. Current chargeback exposure (from code)

What already protects the platform:
- **Before payout:** when a coin purchase is refunded, reversed or charged back, `EarningsHoldService::holdHostsPaidBy()` sets `users.earnings_held_at` on every host the buyer's coins paid, and the buyer's spending is paused (`pauseBuyerSpending`). A held host cannot withdraw until an admin with `withdrawals.approve` releases the hold. Referral reversals hold only the traceable earnings (`referral_earning_holds`).
- **At approval:** the funding-risk panel (`WithdrawalRiskPresenter`) shows who paid the earnings in the balance, with refund/dispute, alert, young-account and recent-purchase flags. Approval needs an audited acknowledgement when flags exist. Withdrawals are approved manually.
- **After payout:** a refund or chargeback that arrives after the host was paid raises the `reversal_after_payout` alert (`EarningsHoldService::recordRealizedLoss`). The money already paid out is not recovered automatically.

The gap: a host can request a withdrawal as soon as her balance reaches ₹500. An admin can approve it the same day. Card chargebacks can arrive weeks later (card network dispute windows are commonly up to about 120 days; this figure is general industry knowledge, not measured on LUVZY traffic). If the paying member's purchase is charged back after the payout, the platform loses the host's share of that spend (the host plan percentage of the coins' value) plus the chargeback fee, and the coins were already consumed.

Size of the risk: no production data exists, so the loss rate is unknown. The risk is highest for colluding pairs (stolen card buys coins, coins are spent on a colluding host, host withdraws fast). The funding-risk panel flags the obvious cases (new payer account, recent purchase share, shared device or network, shared bank account), but an admin can still approve after acknowledging.

## 2. Proposed targeted hold (if the owner approves later)

Goal: hold only the part of a host's earnings that was paid with coins bought in the last N days, not the whole balance.

- **Attribution:** reuse the referral-hold walk (`ReferralEarningsHoldService::attribute`, rule `own_coins_first_v1` / lowest intermediate balance) per purchase: the coins credited by a purchase are the "taint", and each later coin debit that consumed them is traced to the host earning it paid (call minute, gift, chat pack keys).
- **Hold amount:** for each host, the sum of earnings paid by coins from purchases younger than N days (proposal: N = 7 days, configurable), capped at each earning's amount, computed at withdrawal request and approval time. Held paise are subtracted from the withdrawable amount the same way referral holds are (`HostWithdrawalService::maturity`).
- **Storage:** either compute on the fly (no new table; simplest, but more work per request) or record holds with a new `basis` in the existing `referral_earning_holds` design (needs a migration and a rename or a sibling table). Recommendation: compute on the fly first; it needs no new records and nothing to release.
- **Release conditions:** automatically when the purchase is older than N days with no refund, reversal or open dispute; immediately when an admin with `withdrawals.approve` marks the payer as trusted (audited); never while the purchase has an open dispute.
- **Exemptions to consider:** payers with a long clean history (for example 3+ months and several purchases without disputes), to limit the impact on regular members' hosts.
- **Display:** the host app and website already show an "under review" line for referral holds; the same line (with a different text, such as "earnings from recent purchases become withdrawable after 7 days") would be reused. Admin withdrawal page would show the per-payer amounts.

## 3. Operational impact

- Hosts paid mostly by brand-new purchases would wait up to N days for that part of their balance. Earnings from older coins stay instantly withdrawable.
- Support load: hosts will ask why part of the balance is not withdrawable; the in-app line and the Terms must explain it.
- Legal text: the Terms (host earnings and withdrawals section) and the FAQ would need an update, which changes the host-terms text, its hash and version, and therefore triggers another host re-acceptance.
- Cost: one attribution walk per payer per withdrawal request and approval; bounded the same way as the referral walk.

## 4. Owner decisions needed before any implementation

1. Approve or reject a targeted hold at all (it changes the instant-withdrawal rule for part of the balance).
2. The value of N (proposal 7 days) and whether long-standing payers are exempt.
3. Compute on the fly (recommended) or store hold records.
4. Terms wording and the timing of the resulting host re-acceptance.
