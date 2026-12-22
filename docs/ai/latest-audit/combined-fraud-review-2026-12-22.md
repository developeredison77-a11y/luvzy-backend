# Combined fraud exposure review (2026-12-22)

Owner brief item 3. This is an independent security review of the following rules working together:
- instant withdrawals (owner decision 2026-12-21);
- daily gift caps removed (2026-12-19);
- manual approval;
- refund and chargeback holds;
- the 50-gifts-per-call limit.

Approved business rules are not changed. Payment gateway code is owner reserved.

**Economics (seed values).** 1 coin is worth ₹0.20 and the host share is 30%, so a host earns ₹0.06 per coin spent on her. Packs cost ₹0.09 to ₹0.50 per coin. Laundering clean money loses money. Money that is later charged back gains about 12% to 66% of what was paid.

## Threat matrix

| Threat | Existing controls | Residual |
|---|---|---|
| Artificial gift generation | Debit and credit happen in one locked transaction (`CallGiftService.php:259-267`). Caller only, on an ongoing billable call. Server-side price. 100-coin reserve. Host earnings come only from gifts, call minutes, chat packs or admin adjustment. | low |
| User/host collusion | Admin-verified paid hosts, refund/chargeback hold, manual approval | **high (F1)**, medium (F2, F3) |
| Referral abuse | One reward per referral, ₹500 real spend, monthly cap 20, risk checks, reversal never goes below 0 | low alone; medium with F1. Addressed by referral earnings holds (`referral-earning-holds-design.md`) |
| Repeated/automated gifts | Unique (sender, idempotency_key), locking replay check, 50 per call, `throttle:20,1`, 10 new calls per minute | medium (F5) |
| Unauthorized earnings | Per-minute debit then credit, refunds of unstarted minutes with recovery or receivable, receivable blocks approval, one debit per chat grant | low (F6) |
| Withdrawal manipulation | Lock order, reserved debit, idempotency, pending-only cancel, bank change resets verification, snapshot, approval re-checks, verifier/self-credit separation, unique UTR | medium (F4), low (F8 to F11) |
| Duplicate transactions | Unique ledger idempotency key with exact replay, unique minute reversals, unique settlement and request references, unique referral reward | low; no gap |

## Findings and disposition

| ID | Sev | Finding | Disposition |
|---|---|---|---|
| F1 | high | A chargeback filed after payout defeats the earnings hold. At approval the admin cannot see where the host's earnings came from. | Implement: funding-risk panel on Withdrawals/Show (top payers, share, account and purchase age, open payment alerts, refunds/disputes, referral coins, shared signals); audited `acknowledge_funding_risk` when flagged; `reversal_after_payout` realized-loss alert. **F1-b (hold back earnings funded by recent purchases): OWNER DECISION.** |
| F2 | medium | Device and sign-up IP signals are recorded for boys only, so payer and host are never compared. | Implement: record the signals for all account types; flag payer/host links (shared device, shared network, payer contact equal to host phone). Do not add a new gateway fetch (payment reserved). The privacy policy and Data safety must mention that signals are recorded for hosts too. |
| F3 | medium | A bank account shared by several hosts goes undetected, because the columns are encrypted. | Implement: HMAC `account_fingerprint`, indexed and not unique, plus a backfill command; show "same account on hosts #…". |
| F4 | medium | Insider path: an admin credits coins to a boy, the boy gifts the host, and the same admin approves the payout. | Implement: extend the separation-of-duties check to admin coin credits to the host's payers (90 days) and to hold releases by the same admin (30 days). The single-approver exception is audited. |
| F5 | medium | No velocity or concentration signals after the caps were removed. | Implement alerts only: `pair_coins_24h`, `host_single_payer_share_7d`, `new_payer_to_host`, `host_earnings_spike`. |
| F6 | low | Billing relies on app heartbeats; Agora sends only leave events. | Unresolved: needs verification of the Agora NCS subscription (event codes 103/107) on staging. |
| F7 | low | No guard on the coin-economy margin in admin settings. | Implement: audited `confirm_negative_margin` when the host share per coin is greater than or equal to the cheapest pack price per coin. |
| F8 | low | Approval fails open when the host or payout account is missing. | Implement: reject. |
| F9 | low | Approval checks the current bank account, but money goes to the snapshot. | Implement: mismatch banner and confirmation. |
| F10 | low | Releasing a hold has no second check. | Implement: list open disputes in the release form and audit them; separation covered by F4. |
| F11 | low | Create/cancel churn is possible. | Implement: show the host's cancel count in the admin list (display only). |

## Implementation status (after round 3, 2026-12-22)

| ID | Status | What was built |
|---|---|---|
| F1 | Implemented, except F1-b | `WithdrawalRiskPresenter` funding-risk panel on Withdrawals/Show. The window covers the earnings still in the balance plus this request (walked back over earnings credits only: call minutes, gifts and chat packs, capped at 90 days). Withdrawal release credits (cancel, reject, failed payout) and admin adjustment credits do not count, refunded call minutes (a `call_minute_reversals` row) do not count, and admin adjustment debits count against the window. So splitting, cancelling and re-requesting a withdrawal, short refunded calls, or an admin debit do not hide old payers. Payer shares also exclude refunded minutes. Link, refund/dispute and open-alert flags are checked for **all** payers in the window, with no share threshold, so dilution with many small payers does not hide them. Age-based flags keep share thresholds (new account 20%, recent purchase 30%), plus an aggregate flag `payers_new_accounts` when payers younger than 7 days together send 30% or more. Open and acknowledged payment alerts both raise a flag (only resolved alerts drop out). Approval needs `acknowledge_funding_risk` plus `seen_funding_flags`, a hash of each flag's code, payer id and stable detail (alert rules, shared host ids, link kinds, the payers behind a summary flag; never counts or percentages). The server recomputes it and refuses with "risk changed, reload" when the warnings changed; new earnings that only change a percentage do not. Walk caps: 5000 ledger entries, 20 rewards, 1000 payers. When a walk really stops short (reward coins left at the bound, or a cap hit), the flag `review_partial` is raised and also needs the acknowledgement. The panel is computed before the approval locks. Withdrawals/Index shows only cheap flags. `reversal_after_payout` realized-loss alert. **F1-b stays an owner decision.** |
| F2 | Implemented | Device and sign-up network signals (keyed HMAC) are recorded for all account types. Payer/host links shown: shared device, shared network prefix (/24 IPv4, /64 IPv6), payer contact equal to host phone. Device pruning keeps the 3 oldest and 10 newest rows and protects rows shared with another account, oldest first (first evidence), logging any pruned shared row without raw values. |
| F3 | Implemented | `account_fingerprint` (number + IFSC) and `bank_fingerprint` (number + bank code, the first 4 IFSC characters) on payout accounts and on withdrawal payout snapshots. "Same account on hosts #…" matches current accounts and past snapshots. Empty input never fingerprints. Backfill: `php artisan payouts:fingerprint-backfill` (idempotent, writes only those columns). |
| F4 | Implemented | Approval is refused when the approver credited coins to one of the host's payers and that payer paid the host within 90 days after the credit (payment within the last 90 days), or, within 90 days, released referral holds on this host or approved a referral reward whose referrer paid this host. The single-approver exception stays and is audited. Residual: an approver with `payments.reconcile` can acknowledge an alert; the alert still flags and needs the audited funding-risk acknowledgement, but acknowledging an alert is not itself a separation-of-duties conflict. |
| F5 | Implemented | Alerts only (`config/fraud.php`). They now cover gifts, call minutes and chat packs. The share rule also flags the two largest payers together at 95% or more. |
| F6 | Open | Needs Agora NCS (event codes 103/107) verification on staging. |
| F7 | Implemented | `confirm_negative_margin` checks host commission (including the default commission) against the cheapest pack price per coin, re-checks inside the save transaction, and writes the audit entry `coin_revenue.negative_margin_confirmed`. |
| F8 | Implemented | Approval fails closed when the host or payout account is missing. |
| F9 | Implemented | Snapshot/current account mismatch banner and `acknowledge_payout_mismatch`. |
| F10 | Implemented | Release form lists open payer disputes; the audit records them. Referral hold release needs `withdrawals.approve` and is covered by F4. |
| F11 | Implemented | Host cancel count in the admin withdrawal list (display only). |

The alert thresholds in `config/fraud.php` and the panel thresholds in `WithdrawalRiskPresenter` are conservative starting values, not tuned on real data. Changing them is an owner decision.

Tests: `tests/Feature/Admin/AdminWithdrawalFraudProtectionsTest.php`, `AdminWithdrawalFraudRound3Test.php`, `AdminWithdrawalFraudRound4Test.php`, `AdminWithdrawalFraudRound5Test.php`, `tests/Feature/Fraud/*`.

Known residuals (low): an alert resolved by the approver (needs `payments.reconcile`, recent MFA, a note and an audit entry) is not a separation-of-duties conflict; a planned set of 40+ shared device ids can still push a real shared device row out (logged); the F4 coin-credit timing rule counts refunded minutes as payments (can only over-block); `review_partial` will be common for hosts with very many payers.

## Built-in limit
Without a hold-back (F1-b), a chargeback that arrives after a completed payout cannot be recovered automatically. The protections reduce this risk through detection, an audited confirmation and loss alerts; they cannot prevent it.
