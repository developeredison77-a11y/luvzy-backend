# Referral-funded host earnings holds: design (2026-12-22)

Owner brief item 2 (mandatory). Architect plan, approved by the orchestrator. This is a Level 3 change.

## Problem
1. Boy A refers boy B. When B has paid ₹500 for coins, A gets 500 bonus coins (`ReferralRewardService`).
2. A spends the coins on gifts, call minutes or chat packs, and those pay hosts.
3. B refunds or charges back. The reward is reversed. If A has already spent the coins, only `reversal_shortfall` and an admin case are recorded (`ReferralRewardService.php` ~336-375).
4. Hosts paid from those coins are not held:
   - `EarningsHoldService::hostsPaidBy` only covers the refunded purchase itself.
   - It holds the whole host (`users.earnings_held_at`).
5. Withdrawals are instant since 2026-12-21, so the money can leave before anyone reviews it.

## Constraints
- **No change to approved rules:** instant request at a ₹500 minimum, manual approval, 7 days informational only, pending-only cancel, referral rules, 50 gifts per call, no daily gift caps.
- **No ledger or balance edits:** no `wallet_ledger_entries` row and no `wallet_accounts.balance_units` value is written by a hold or a release.
- **No gateway code change:** hooks use the existing refund and dispute evaluation (`ReferralHooks` queues `EvaluateReferral`).
- **No whole-host freeze:** the existing `earnings_held_at` stays for refunded purchases and suspected hosts.

## A. Attribution rule `own_coins_first_v1` (Lowest Intermediate Balance Rule)

No coin-lot tracking exists. Every coin posting stores `balance_after` under the wallet lock (`MemberWalletService.php:92-143`), so attribution is computed afterwards from the ledger.

**The walk.** Walk the referrer's coin-wallet ledger by id, from after `reward.credit_ledger_entry_id` up to a bound:
- Start with `taint = reward.coins`.
- For each entry: `newTaint = min(taint, entry.balance_after)`, then `consumed = taint − newTaint`.
- Credits never raise taint. Stop when taint reaches 0.
- A debit with `consumed > 0` spent reward coins.
- `T` = total consumed over all debits. Spotlight and admin debits absorb taint but hold nobody.

**Debit to host earning (paired idempotency keys):**

| Spend | Debit key | Earning key |
|---|---|---|
| Call minute (`CallBillingService.php:124-131,292-299`) | `call:{id}:minute:{n}` | `…:earning` |
| Gift (`CallGiftService.php:259-267`) | `call:{callId}:gift:{giftId}` | `…:earning` |
| Chat (`ChatMessagingService.php:616-648`) | hashed key, `reference_type=chat_message_allowance`, `reference_id=grant` | `chat-extension:{grant}:earning` |

- A call minute is skipped when its `:reversal` credit exists.
- A debit with no earning entry (Spotlight) is skipped.

**Bound:**
- Reversal: `reversal_ledger_entry_id`. If it is null, use the wallet's max entry id at reversal time (wallet locked).
- Backfill: the last entry with `created_at ≤ reversed_at`.
- Pending dispute: the current max entry id.

**Held amount per spend (integer arithmetic, rounded down):**
- Reversal: `held = intdiv(earning_paise × consumed × min(S,T), debit_units × T)`, where `S = reversal_shortfall`. No holds when `S = 0`.
- Pending dispute: `held = intdiv(earning_paise × consumed, debit_units)`. Applies only when `S_now = coins − min(coins, current coin balance) > 0`.
- Rows with `held = 0` are skipped.

**Why this is fair to hosts:**
- A host is held only for spending the referrer could not have paid without the reward.
- Top-ups do not re-taint.
- The total is capped at the real unrecovered shortfall.
- Only the attributed paise is held; the rest of the host's balance stays withdrawable.
- The result is deterministic: it depends only on earlier ledger entries.

**Worked example.** Host plan 30%, 1 coin = 30 paise to the host.

| Step | Event | Balance after | Taint | Consumed |
|---|---|---|---|---|
| start | | 300 | | |
| reward | +500 | 800 | 500 | |
| E1 | gift 200 → H1 | 600 | 500 | 0 |
| E2 | min 1, 100 → H2 | 500 | 500 | 0 |
| E3 | min 2, 100 → H2 | 400 | 400 | 100 |
| E4 | min 3, 100 → H2 | 300 | 300 | 100 |
| E5 | min 4, 100 → H2 | 200 | 200 | 100 |
| E6 | buy +1000 | 1200 | 200 | |
| E7 | chat 150 → H3 | 1050 | 200 | 0 |
| E8 | gift 950 → H1 | 100 | 100 | 100 |

- T = 400. The reversal debits min(500, 100) = 100, so S = 400.
- Holds: H2 = 3 × 3000 = 9000 paise. H1 (E8 only) = 28500 × 100 / 950 = 3000 paise. H3 = 0.
- Total ₹120 = 400 coins × ₹0.30.

## B. Data model
Migration `2026_12_22_000001_create_referral_earning_holds_table.php`. It is additive and does not backfill any existing row.

| Column | Type |
|---|---|
| id | pk |
| referral_reward_id | FK referral_rewards, restrict |
| host_user_id | FK users |
| basis | string(16): `dispute_pending` / `reversal` |
| debit_ledger_entry_id | FK wallet_ledger_entries, restrict |
| earning_ledger_entry_id | FK wallet_ledger_entries, restrict |
| attributed_coins | unsigned int |
| held_paise | unsigned bigint |
| status | string(12): `active` / `released` |
| released_at | nullable timestamp |
| release_reason | string(32) nullable |
| released_by_admin_id | FK admin_users nullable, nullOnDelete |
| timestamps | |

- **Unique** `(referral_reward_id, earning_ledger_entry_id, basis)`. This prevents duplicate holds.
- Indexes: `(host_user_id, status)` and `(referral_reward_id, status)`.
- MySQL-only CHECKs: `held_paise > 0` and `attributed_coins > 0`.
- Amounts are never updated. Only `status` and the release fields change.
- Release reasons:
  - system: `dispute_cleared`, `superseded_by_reversal`, `recovered_from_referrer`, `source_reversed`;
  - admin: `case_resolved`.

## C. Lock order

| Path | Order |
|---|---|
| Referral engine | referral_codes → referrals → referral_rewards → referrer coin wallet → **host earnings wallets (ascending id)** → hold rows |
| Admin resolve | referral_codes → referrals → referral_rewards → **affected host earnings wallets (ascending id)** → hold rows (update only; a release only increases availability) |
| Pending refresh (before create/approve, own transaction) | referral_codes → referrals → referral_rewards → referrer coin wallet → host earnings wallets → hold rows |
| Withdrawal create | host user → payout → earnings wallet → receivables (locking) → hold rows `sharedLock()` SUM |
| Approve | withdrawal → host user → payout → earnings wallet → receivables → hold rows `sharedLock()` |
| Settle completed | withdrawal → host user → **earnings wallet (new lock)** → hold rows `sharedLock()` |
| Cancel | unchanged |

Invariants:
- The coin wallet is always locked before any earnings wallet.
- Earnings wallets are locked in ascending id.
- Hold rows are touched last.
- A hold is inserted only while that host's earnings wallet is locked.

## D. Service `App\Services\Referrals\ReferralEarningsHoldService`
- **`attribute(reward, boundEntryId)`:** pure read. Chunked walk; earning lookups batched 500 at a time.
- **`syncPendingDispute(referral, reward)`:**
  - Releases `source_reversed` rows.
  - If `S_now > 0`, inserts the missing pending rows.
  - Never re-holds an earning that already has a row (active or released).
  - Writes an event only when it inserts rows.
- **`applyReversal(referral, reward)`:**
  - Releases active pending rows, as `superseded_by_reversal`, or `recovered_from_referrer` when S = 0.
  - If S > 0, inserts reversal rows.
- **`release(reward, ?basis, reason, ?admin)`:**
  - `UPDATE … WHERE id IN (…) AND status='active'` under the reward lock.
  - Writes an event only when the affected count is above 0.
- **Queries:** `activeHeldPaise(hostId, lock)`, `activeForHost(hostId)`, `forReward(rewardId)`.
- **After commit:** `MemberPageUpdated(hostId, ['earnings'])` per affected host, plus a `Log::warning`.

## E. Hooks (inside existing transactions)

**`ReferralRewardService::reverse()`** calls `applyReversal` after its save and events.

**`reviewCredited()`:**
- Pending dispute with the case open for `dispute_pending`: calls `syncPendingDispute`.
- No pending dispute: calls `release(reward, 'dispute_pending', 'dispute_cleared')`.

**`resolveCase()`:**
- If active holds exist and the admin lacks `withdrawals.approve`, it throws `ReferralActionRejected::RELEASE_NEEDS_PAYOUT_APPROVER`.
- After the resolve it calls `release(reward, null, 'case_resolved', admin)`.

**`ReconcileReferrals`:**
- Adds a pass over REVERSED rewards with `case_status=open`. It runs `applyReversal` with the full lock order and is idempotent, so it also backfills existing cases.
- Adds a read-only check `active_hold_on_resolved_case`.

## F. Withdrawals

**`HostWithdrawalService::maturity()`:**
- `free = max(0, balance − unreserved − receivables − activeHeldPaise(host, lock))`.
- `eligibility()` adds `referral_review_balance` (rupees, additive).

**`WithdrawalReviewService::transition('approved')`:**
- Computes `blocking = max(0, held − max(0, balance − receivables − legacyUnreserved(excluding this request)))`.
- If blocking > 0, it refuses with: "₹{held} of this host's earnings is held for referral case(s) #…; approving would pay ₹{blocking} of it. Reject (the host can request a smaller amount) or resolve the case first."
- The audit record adds `referral_held_paise` and `referral_blocking_paise`.

**`settle('completed')`:**
- Uses the same blocking calculation.
- If blocking > 0, it requires `acknowledge_referral_hold=true` and `expected_referral_held_minor` equal to the current amount. A stale value returns 422 "hold changed, reload".
- The acknowledgement is audited.
- `UpdateWithdrawalSettlementRequest` gets both fields (`exclude_unless:status,completed`).

## G. Admin UI

**Withdrawals/Show**, section "Referral dispute holds":
- **Summary:** total held, wallet balance, this request, whether approval is blocked (with the blocking amount), and the uncovered amount (held minus balance, meaning already withdrawn).
- **One row per hold:**
  - case link (needs `referrals.view`), case status and reason;
  - basis label and referrer user id;
  - source (Call #id minute n / Gift on call #id / Chat pack #grant) and the time spent;
  - coins spent, reward coins within them, host earning ₹ and held ₹.
- The last 10 released holds.
- A red alert when approval is blocked. The server decides.
- An acknowledgement checkbox in the mark-paid dialog when blocking > 0.

**Withdrawals/Index:** a "Held ₹X" badge, from one grouped query per page.

**Referrals/Show:**
- An "Affected host earnings" table.
- The resolve dialog says: "releases N holds totaling ₹X for M hosts; no coins or earnings move".
- Resolve is disabled, with an explanation, when the admin lacks `withdrawals.approve`.

**5b, display only.** `WithdrawalRiskPresenter` adds a collusion-signal panel on Withdrawals/Show:
- the top 5 payers of this host in the last 30 days (paise and % share);
- whether each payer shares a `user_risk_signals` kind with the host (kinds only, never values);
- whether each payer received a referral reward in the last 90 days.

It never blocks.

**Permissions and MFA:**
- Pages stay on `withdrawals.review` / `referrals.view`.
- Resolve: `referrals.manage` + `admin.mfa.recent`, plus `withdrawals.approve` when holds are active.
- No new permission slug.

## H. Audit
- **`referral_events` type `earnings_held`.** Data: basis, rule, bound_ledger_entry_id, consumed T, shortfall S, hold_ids, per_host paise, total.
- **`referral_events` type `earnings_released`.** Data: reason, hold_ids, per_host, total. Actor is the admin, or null for the system.
- **`AdminAuditService`:**
  - `referrals.case.resolved` records before (`active_hold_ids`, `active_held_paise`) and after (`released_hold_ids`, `released_paise`).
  - `withdrawals.approved` and `withdrawals.paid` record the referral fields.

## Built-in limits
- Earnings withdrawn before the dispute existed cannot be protected without delaying withdrawals, which would change a business rule. They are shown as "uncovered" for investigation.
- During a pending dispute, the hold covers the full attribution until the outcome is known.

## Owner decisions applied (defaults, matching the brief's requirements 4, 7 and 10)
1. Hold during an open chargeback when the referrer's balance cannot cover the reward: **yes**.
2. Release automatically when the dispute is won: **yes**.
3. An admin resolve releases the holds. A suspected host gets the existing account-level hold. There is no forfeiture: **yes**.
4. Releasing active holds needs `withdrawals.approve`: **yes**.
5. Separation of duties (an admin who released holds on a host, or approved a reward whose referrer paid that host, cannot approve that host's withdrawal for 90 days): **implemented in round 3 (F4/B2)**, with the existing audited single-approver exception.
6. Backfill existing open reversal cases through reconcile: **yes**.
7. The host sees the amount "under review": API field `referral_review_balance`, plus a one-line display in the app and website earnings pages.
8. No push notification for a hold.

## Round 3 changes (after independent review, 2026-12-22)

The first implementation was reviewed by a reviewer, a security reviewer and a MySQL race tester. These changes close the confirmed findings:

| Ref | Change |
|---|---|
| A1 | `HostWithdrawalService::referralHoldPosition()` no longer excludes the request under review from the legacy unreserved total. An unreserved request still sits in the balance, so excluding it let an older unreserved request pay held earnings. |
| A2 | Every engine path (reversal, pending sync, admin resolve release, reconcile backfill, pending refresh) locks the affected hosts' earnings wallets in ascending id **before** any locking read or update of hold rows. Withdrawal paths lock the wallet first too, so there is no cycle. |
| A3 | Migration `2026_12_22_000003_round3_hold_lock_order_and_payout_fingerprints.php` drops the foreign key on `referral_earning_holds.host_user_id` (the index stays). With the key, InnoDB took a shared lock on the host's `users` row during the hold insert, after the wallets, which deadlocked with call billing and withdrawal create (users before wallet). It also adds the index `wallet_ledger_entries(wallet_account_id, id)` for the walk. |
| A4 | Refunded call minutes (debits with a `:reversal` credit) are excluded from T, so a refund no longer shrinks a hold. `held ≤ shortfall × host share` still holds. |
| A5 | The total active held paise per earning ledger entry is capped at that earning's amount across all rewards, checked under the wallet lock. Two rewards of one referrer can no longer hold the same earning twice. |
| A6 | The earning lookup uses `sharedLock()` on the unique idempotency key, so a spend committed between the snapshot and the wallet lock is seen. |
| A7 | Resolving a `dispute_pending` case while the dispute is open, or when active holds exist, needs `withdrawals.approve`. `refreshPendingForHost()` re-syncs pending-dispute holds for that host's open cases before withdrawal create and before approval, in its own transaction with the engine lock order. |
| A8 | `release()` returns the ids it really released; the resolve audit records those ids, not a pre-transaction read. |
| A9 | Withdrawal payout snapshots store `account_fingerprint` and `bank_fingerprint` (keyed HMAC, never the number) at create. Old rows are filled by `php artisan payouts:fingerprint-backfill`. |

Round 4 (second review pass):
- `refreshPendingForHost()` looks only at open pending-dispute cases that can touch this host: the reward already holds this host's earnings, or the referrer paid this host after the reward credit (an earning of the host paired with a coin debit of the referrer, the same pairing `attribute()` uses). At most 200 cases per call; hitting the cap is reported. One failing case does not stop the others. It now also runs before `settle('completed')`.
- Resolving a case whose payment dispute is still open (with no holds) is refused with its own reason `RESOLVE_OPEN_DISPUTE_NEEDS_PAYOUT_APPROVER` and an accurate message.
- New tests: `tests/Feature/Referrals/ReferralEarningHoldRound4Test.php`.

Approval panel and fraud signals (B1 to B8, round 4 B1 to B7) are recorded in `combined-fraud-review-2026-12-22.md`.

New tests: `tests/Feature/Referrals/ReferralEarningHoldRound3Test.php` and `tests/Feature/FinancialMySqlReferralEarningHoldRaceTest.php` (13 MySQL concurrency cases, R1 to R7: reversal racing a withdrawal request; two concurrent evaluations creating each hold once; admin resolve racing a reversal; two concurrent resolves releasing once; approval racing hold creation; a gift racing a reversal; multi-host hold creation racing three host withdrawals without deadlock).

**Still open (low):** a pending-dispute hold covers the full attribution while the dispute is open; it is not reduced to the current shortfall until the outcome is known (by design, item 1 above).
