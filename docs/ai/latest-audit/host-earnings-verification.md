# Host earnings and withdrawals: implementation verification (2026-12-18, read-only)

Submitted for owner review. **No code, setting, plan, rate or database was changed.** No production system or database was accessed.

**Source baseline.**
- Backend `main` at `17c9502`, with this round's uncommitted fixes in the working tree.
- Where production (`HEAD`) differs from the working tree, this report says so (see R1).
- Paths are relative to `luvzy-backend/` unless another repo is named.

**Classification.**

| Label | Meaning |
|---|---|
| VERIFIED IN SOURCE | Read in code by the lead or by an explorer agent, and the key lines were checked by the lead |
| TESTED | An automated test asserting the behaviour ran in this session and passed |
| NOT TESTED | No test or runtime evidence |
| UNKNOWN | Cannot be determined from the repository, for example production database values |

**Evidence run on 2026-12-18.**
- phpunit (in-memory SQLite) on 20 money test classes: **260 tests, 2901 assertions, all pass**.
  - Classes: `RevenueShareCalculatorTest`, `CallBillingTest`, `CallBillingLookaheadTest`, `CallGiftApiTest`, `CallGiftBoundaryTest`, `CallGiftDailyCapTest`, `CallGiftServiceSmokeTest`, `ChatPayPerUseTest`, `EarningsHoldTest`, `HostEarningsApiTest`, `HostPlanEligibilityTest`, `HostCallPlanManagementTest`, `GirlHostPlansTest`, `RefundCoinHoldTest`, `WalletApiTest`, `Admin/AdminWithdrawalReviewTest`, `Admin/AdminWithdrawalSettlementTest`, `Admin/AdminWalletLedgerTest`, `Admin/AdminDashboardEarningsTest`, `Admin/CoinRevenueManagementTest`.
- MySQL multi-process race suite (synthetic database, same day): **83 tests, 1751 assertions, 0 failures**. It includes call, chat, gift and withdrawal concurrency.

## 1. Exact formulas

### Host earning for any paid service (VERIFIED IN SOURCE, TESTED)

`app/Services/Wallet/RevenueShareCalculator.php::split()` (lines 73-93) is the single formula for chat packs, audio minutes, video minutes and call gifts:

```
grossMicroINR = coins × coinValueMicroInr
grossPaise    = roundHalfUp(grossMicroINR / 10,000)
hostPaise     = roundHalfUp(grossMicroINR × shareHundredths / 100,000,000)
companyPaise  = grossPaise − hostPaise
roundHalfUp(n / d) = intdiv(n + intdiv(d, 2), d)        // integer only, no floats
```

- The share is the host's plan `commission_percentage`, for example `30.00`, so `shareHundredths = 3000`.
- The coin value is micro-INR per coin. `0.200000` INR is stored as `200000`.

### Per call minute (VERIFIED IN SOURCE, TESTED)

```
caller debit per started minute = call_sessions.rate_coins_per_minute     (snapshot of plan audio/video rate)
host credit per started minute  = split(rate, call.commission_percentage, call.coin_value_micro_inr).hostPaise
```

- Code: `CallBillingService::chargeMinute()` (lines 112-148) and `CallBillingService::creditHost()` (lines 276-302).
- The split is computed per minute. Each minute is rounded to the paisa on its own.
- **Exception (2026-12-24, short paid call refund):** minute 1 of a paid call that ends within 10 s of answer is reversed in full. The caller gets the coins back, and the host's minute-1 earning is reversed. The reversal uses the paise stored on the minute-1 earning row, not a new split. See `docs/ai/decisions.md`, 2026-12-24.

## 2. Configured values

| Item | Seeded and code default | Production value | Status |
|---|---|---|---|
| Host share | `30.00` % on all 3 plans (`database/seeders/HostCallPlanSeeder.php:15-17`). The setting `finance.default_host_commission_percent` is `30.00` (`CoinRevenueSettingsSeeder.php:17`). | Admin-editable per plan. The seeder never overwrites existing plans. | Seed: VERIFIED IN SOURCE, TESTED (`RevenueShareCalculatorTest`, `GirlHostPlansTest`). Production: **UNKNOWN** |
| Coin value | `coin.inr_per_coin = 0.200000`, i.e. ₹0.20 per coin, 100 coins = ₹20 (`CoinRevenueSettingsSeeder.php:15`; fallback `RevenueShareCalculator::DEFAULT_INR_PER_COIN`) | Admin-editable on Admin → Coin economy | Seed: VERIFIED IN SOURCE, TESTED. Production: **UNKNOWN** |
| Minimum withdrawal | `finance.minimum_settlement_minor = 50000` paise = **₹500** (`CoinRevenueSettingsSeeder.php:18`; admin fallback 50000 at `CoinRevenueController.php:83`) | Admin-editable | Seed: VERIFIED IN SOURCE. Production: **UNKNOWN** |
| Earnings hold | `finance.earnings_hold_days`, default `config/earnings.php` `hold_days = 7` (env `EARNINGS_HOLD_DAYS`), clamped to 0..90 | Admin-editable | VERIFIED IN SOURCE, TESTED (`EarningsHoldTest`). Production: **UNKNOWN** |
| Paid calls enabled | Refused unless `AGORA_PAID_ENFORCEMENT_VERIFIED=true` and Agora REST/NCS credentials are set (`AgoraTokenService::paidReady()`, used in `CallService` lines 95, 157, 524, 796, 847, 947). Default `false`. | Production env not visible | VERIFIED IN SOURCE. Production: **UNKNOWN**. If the flag is false, no paid call or call earning happens in production. |

### Seeded host plans (`HostCallPlanSeeder.php:15-17`)

| Plan | Audio coins/min | Video coins/min | Chat pack (20 messages) | Host share | Lifetime withdrawals needed to use the plan | Default |
|---|---|---|---|---|---|---|
| Friendly | 20 | 40 | 10 coins | 30.00 % | ₹0 | yes |
| Standard | 30 | 60 | 15 coins | 30.00 % | ₹20,000 | no |
| Premium | 40 | 80 | 20 coins | 30.00 % | ₹50,000 | no |

- The host's plan (`users.host_call_plan_id`) sets the rate. The caller does not choose it.
- Audio and video rates are plan columns `audio_coins_per_minute` and `video_coins_per_minute` (`database/migrations/2026_11_16_000004_create_host_call_plans.php`).
- A call is billable only when the host `is_paid_host` and the rate is above 0 (`CallService.php:1032,1042`).
- Status: VERIFIED IN SOURCE.

## 3. Worked examples (seeded values; ₹0.20 per coin; 30 % share)

**Duration rule (VERIFIED IN SOURCE, TESTED).**
- Billing is per **started** minute, with a minimum of 1 minute.
- The formula is `max(1, ceil(elapsed_µs / 60,000,000))` (`CallBillingService::ceilMinutes`, lines 336-339).
- A call of exactly 600.000 s is 10 minutes. A call of 600.001 s is 11 minutes.

| Plan | Call | Coins charged | Gross | Host earns | Company keeps |
|---|---|---|---|---|---|
| Friendly (default) | 10 min audio | 10 × 20 = **200** | ₹40.00 | 10 × ₹1.20 = **₹12.00** | ₹28.00 |
| Friendly (default) | 10 min video | 10 × 40 = **400** | ₹80.00 | 10 × ₹2.40 = **₹24.00** | ₹56.00 |
| Standard | 10 min audio | 300 | ₹60.00 | **₹18.00** | ₹42.00 |
| Standard | 10 min video | 600 | ₹120.00 | **₹36.00** | ₹84.00 |
| Premium | 10 min audio | 400 | ₹80.00 | **₹24.00** | ₹56.00 |
| Premium | 10 min video | 800 | ₹160.00 | **₹48.00** | ₹112.00 |

Step by step for a Friendly audio minute:
- `20 × 200,000 µINR = 4,000,000 µINR`.
- Gross is `4,000,000 / 10,000 = 400 paise`.
- Host is `4,000,000 × 3,000 / 10^8 = 120 paise`.

With the seeded values, per-minute rounding loses nothing. A coin value that produces fractional paise rounds each minute half-up (tested: `AdminDashboardEarningsTest` with ₹0.333333 per coin).

Tested numeric anchors:
- `RevenueShareCalculatorTest:21-38`: audio 20 coins gives 400 paise gross, 120 host, 280 company. Video 40 coins gives 800 / 240 / 560. A chat pack of 10 coins gives 200 / 60 / 140.
- `CallBillingTest:32`: a 40 coin/min call is 240 paise per minute. Two minutes give the host 480 paise, and the API returns `amount` '4.80'.

**Prepaid look-ahead (VERIFIED IN SOURCE, TESTED).**
- Minute 1 is charged when the call is accepted (`CallService::accept`, line 207).
- The next minute is prepaid about 40 s before it starts (`agora.billing_lookahead`, 35-55 s).
- On end, prepaid minutes that never started are refunded to the caller, and the host earning for them is recovered (`CallBillingService::reverseUnstartedMinutes`, lines 203-245). The caller pays only for started minutes.
- Short paid call refund (2026-12-24): a paid call that ends within `agora.call_grace_seconds` (10 s, inclusive) of answer is refunded for minute 1. At most `agora.call_grace_daily_limit` (3) such refunds per caller per Asia/Kolkata day. Gifts are not refunded. Set either value to 0 to disable.
- Otherwise there is no free minute.
- Unanswered, rejected, cancelled and missed calls are not billed.
- If minute 1 cannot be paid, the call fails as `insufficient_balance` and nothing is charged.

## 4. Answers to the 18 questions

| # | Question | Finding | Status |
|---|---|---|---|
| 1 | Audio and video rates | Set by the host's plan (`host_call_plans.audio_coins_per_minute` and `video_coins_per_minute`). Copied to `call_sessions.rate_coins_per_minute` when the call is created (`CallService.php:968`). | VERIFIED IN SOURCE, TESTED (`CallBillingTest::test_audio_calls_use_the_audio_rate`) |
| 2 | Caller coins per minute | Seeded: audio 20/30/40 and video 40/60/80 coins per minute (Friendly, Standard, Premium). Production values UNKNOWN. | VERIFIED IN SOURCE, TESTED |
| 3 | Rounding and billing | Prepaid per started minute, ceiling at microsecond precision, minimum 1 minute. Unstarted prepaid minutes are refunded at end. A paid call that ends within 10 s of answer also refunds minute 1 (at most 3 per caller per Asia/Kolkata day; 2026-12-24). If balance runs out the call ends at `funded_until`. A stale heartbeat ends billing at the last sign of life. | VERIFIED IN SOURCE, TESTED (`CallBillingTest`, `CallBillingLookaheadTest`) |
| 4 | Host earning per call | Per minute: `split(rate, share, coin value).hostPaise`. Earnings are stored in **paise (INR)**, not coins. Examples in section 3. | VERIFIED IN SOURCE, TESTED |
| 5 | Share % | **Configurable per plan** (`commission_percentage`, decimal 5,2, 0-100 %). Seeded **30 %** on all plans. Not 60 %. | VERIFIED IN SOURCE, TESTED. Production: UNKNOWN |
| 6 | Gross or net basis | **Gross**: coins spent × coin value × share. | VERIFIED IN SOURCE, TESTED |
| 7 | Deductions before the share | **None**. No GST, gateway fee, Play fee, Agora cost, refund or chargeback is subtracted in `split`, `creditHost`, `CallGiftService` or `ChatMessagingService`. Razorpay fee and tax values exist only as planning or reporting settings (`CoinRevenueSettingsSeeder.php:35-53`). Refunds and chargebacks are handled afterwards: see row 14. | VERIFIED IN SOURCE |
| 8 | Earning sources | Audio minutes (`call_minute_earning`), video minutes (same type), call gifts (`call_gift_earning`, using the call's snapshot share and coin value, `CallGiftService.php:235`), chat packs (`chat_extension_earning`, paid when the pack completes), and admin adjustments (`admin_adjustment`). **None** from Spotlight, welcome plan, referrals or signup bonuses: Spotlight only debits the buyer, and no referral or bonus code was found. | VERIFIED IN SOURCE, TESTED (gift: `CallGiftServiceSmokeTest`, a 300-coin gift gives 1800 paise; chat: `ChatPayPerUseTest`) |
| 9 | Credit timing | The ledger credit is **immediate**, in the same transaction as each minute debit. A credit is **pending** (not withdrawable) for `finance.earnings_hold_days` (default 7) days, computed on the fly by `EarningsMaturationService::pending()`. Earnings from before the hold was introduced count as matured. | VERIFIED IN SOURCE, TESTED (`EarningsHoldTest`) |
| 10 | Coins to rupees | Converted **when credited**: `coins × coin.inr_per_coin`, snapshotted per call (`call_sessions.coin_value_micro_inr`) and per chat pack (`plan_snapshot`, see R1). The earnings wallet is `unit_code INR_PAISE`. Withdrawals do no conversion; the amount is already paise. | VERIFIED IN SOURCE, TESTED |
| 11 | Minimum withdrawal | `finance.minimum_settlement_minor`, seeded 50000 paise = ₹500, read live (`HostWithdrawalService::minimumAmountPaise`, lines 223-229). The maximum is the withdrawable balance. There is no daily or monthly limit or cooldown, only `throttle:6,1`. Preconditions: host verified, payout account verified, no earnings hold. | VERIFIED IN SOURCE, TESTED (`HostEarningsApiTest`) |
| 12 | Bank accounts | Bank only (holder, bank, account number 9-18 digits, IFSC). **No UPI.** Fields are encrypted with Laravel `encrypted` casts (`HostPayoutAccount.php:21-24`); only `last4` is plaintext. Each withdrawal stores an encrypted, immutable snapshot (`withdrawal_payout_details`). The member API masks the number. **Verification is manual by an admin; no penny-drop.** It needs `withdrawals.approve`, MFA step-up and a reason, and it is audited. Editing details resets verification to pending. Full numbers are visible to an admin with `withdrawals.approve` and MFA, only while a request is pending or approved, and each view is audited. | VERIFIED IN SOURCE, TESTED (`HostEarningsApiTest`, `AdminWithdrawalReviewTest`) |
| 13 | Payout method | **Manual.** An admin approves, pays outside the system, then marks completed with a unique UTR (`settlement_reference`) or failed (`WithdrawalReviewService::transition` and `::settle`). There is no RazorpayX or other payout integration. | VERIFIED IN SOURCE, TESTED (`AdminWithdrawalSettlementTest`) |
| 14 | Failed, reversed, refunds, adjustments | A request debits (reserves) the balance at once (`withdrawal:{ref}:reserve`). Reject or fail credits it back once (`withdrawal:{ref}:release`). Unstarted call minutes are reversed. Host earnings already withdrawn become a receivable, recovered from later earnings (`CallEarningsReceivableService`). A refund or chargeback **holds** the hosts the buyer paid, pauses the buyer's spending, and needs an audited admin release; automatic reversal of host earnings for a refunded purchase was not found. Admin wallet adjustments need `wallets.adjust`, MFA, a UUID idempotency key and a reason, and they are ledgered and audited. | VERIFIED IN SOURCE, TESTED (`EarningsHoldTest`, `CallLateLeaveReconciliationTest` (not run this session), `AdminWalletLedgerTest`, `AdminWithdrawalSettlementTest`) |
| 15 | Admin changes and past earnings | Plan %, rates and coin value are snapshotted per call (and per chat pack in the working tree, R1). Earned paise sit in ledger rows, so changes do not alter earned balances. **Exception:** changing `earnings_hold_days` changes, retroactively, how much of an existing balance is pending versus withdrawable (not the amount). Changing the minimum withdrawal affects only new requests. Raising a plan's lifetime threshold moves hosts down a plan, affecting future rates only. | VERIFIED IN SOURCE, TESTED (`CallBillingTest:301,320`, `ChatPayPerUseTest`) |
| 16 | Immutable ledger | `wallet_ledger_entries`: every movement has a unique `idempotency_key` and `balance_after`. Model hooks refuse update and delete (`WalletLedgerEntry.php:36-37`; also `AdminAuditLog`, `WithdrawalStatusHistory`, `WithdrawalPayoutDetails`). Corrections are new offsetting rows. **Database-level immutability is absent**: no triggers exist, so raw SQL could still change rows. | VERIFIED IN SOURCE, TESTED (`AdminWalletLedgerTest`) |
| 17 | Duplicate earnings | Ledger keys per minute (`call:{id}:minute:{n}:earning`), per gift and per chat grant, with unique indexes, `lockForUpdate` and transactions. A replay returns the original row. Settlement runs under locks on participants, then the call, then the wallet, and only bills while `billed_minutes < target`. No double-credit path was found. | VERIFIED IN SOURCE, TESTED (`CallBillingTest::test_repeated_heartbeats_settles_and_ends_never_double_charge`; MySQL race suite 83/83 incl. `FinancialMySqlCallConcurrencyTest`, `GiftRaceTest`, `WithdrawalConcurrencyTest`) |
| 18 | Consistent figures | Website and app call the same endpoints and show server values. Neither multiplies coins by a rate. The admin panel reads the same ledger. Display differences only (see section 7). | VERIFIED IN SOURCE. Cross-client equality at runtime is NOT TESTED. |

## 5. Withdrawal workflow (VERIFIED IN SOURCE, TESTED)

1. The host saves bank details (`POST /host/payout-account`). Status becomes `pending`.
2. An admin verifies the account by hand (`PATCH /admin/users/{user}/payout-account/verification`, MFA, reason, audited).
3. The host checks `GET /host/withdrawals/eligibility`. Withdrawable is the wallet balance minus pending (held) earnings, outstanding receivables and legacy reservations.
4. The host requests `POST /host/withdrawals` (amount of at least the minimum and at most withdrawable, plus an idempotency key). Coins are reserved immediately. Status is `pending`.
5. An admin approves or rejects (`PATCH /admin/withdrawals/{id}/status`, MFA). Approval checks:
   - no earnings hold;
   - the host is active;
   - the account is still verified;
   - separation of duties: the account verifier cannot approve, unless no other admin can;
   - no admin who credited this host in the last 90 days approves;
   - receivables are cleared.
   Rejection releases the reservation once.
6. An admin pays outside the system, then `PATCH /admin/withdrawals/{id}/settlement` marks it completed with a unique UTR, or failed. Failed releases the reservation once.
7. The host is notified on each status change.

Statuses used: `pending`, `approved`, `rejected`, `completed`, `failed`. `under_review`, `processing` and `cancelled` appear in constants but no code path sets them. There is no member cancel endpoint.

## 6. Tables, models, services and endpoints

**Tables.**
- Plans: `host_call_plans`, `host_call_plan_selections`.
- Calls: `call_sessions` (snapshots `rate_coins_per_minute`, `commission_percentage`, `coin_value_micro_inr`, `host_earnings_paise`, `billed_minutes`, `funded_until`), `call_minute_reversals`, `call_gifts`.
- Chat: `chat_message_allowance_grants` (`plan_snapshot`).
- Ledger: `wallet_accounts` (`asset_type` coins or earnings), `wallet_ledger_entries`.
  - Unstarted-minute refunds use keys `call:{id}:minute:{n}:reversal` and `call:{id}:minute:{n}:earning:reversal` (types `call_minute_reversal`, `call_earning_recovery`).
  - Short call refunds reuse those key shapes for minute 1 with new types: `call_grace_refund` (caller, shown as "Refund: short call") and `call_grace_earning_recovery` (host, negative).
  - `call_minute_reversals` with `minute = 1` only comes from the short call refund. Unstarted-minute refunds never reverse minute 1.
- Withdrawals: `withdrawal_requests`, `withdrawal_status_histories`, `withdrawal_payout_details`.
- Bank accounts: `host_payout_accounts`, `host_payout_account_audits`.
- Settings: `coin_revenue_setting_revisions` (settings are revisioned with `effective_from`).
- Audit: `admin_audit_logs`.

**Models.** `HostCallPlan`, `CallSession`, `ChatMessageAllowanceGrant`, `WalletAccount`, `WalletLedgerEntry`, `WithdrawalRequest`, `WithdrawalStatusHistory`, `WithdrawalPayoutDetails`, `HostPayoutAccount`, `CoinRevenueSettingRevision`.

**Services and methods.**
- Split and conversion:
  - `Wallet\RevenueShareCalculator::price`, `::split`, `::coinValueMicroInr`
  - `Wallet\HostEarningsCreditService::credit`
  - `Wallet\MemberWalletService::post`, which locks, applies idempotency and replays
- Calls:
  - `Calls\CallService::quote`, `::accept`, `::end`, `::endByAdmin`
  - `Calls\CallBillingService::settle`, `::chargeMinute`, `::creditHost`, `::reverseUnstartedMinutes`, `::reconcileProviderLeave`, `::finish`
- Gifts and chat:
  - `Calls\CallGiftService::give`
  - `ChatMessagingService::send`, `::openPack`, `::payPack`
- Holds and recovery:
  - `Wallet\EarningsMaturationService::holdDays`, `::pending`
  - `Wallet\EarningsHoldService::holdHostsPaidBy`, `::pauseBuyerSpending`
  - `Wallet\CallEarningsReceivableService::collect`
- Withdrawals:
  - `HostWithdrawalService::create`, `::releaseReservation`, `::minimumAmountPaise`
  - `Admin\WithdrawalReviewService::transition`, `::settle`
- Admin:
  - `Admin\WalletLedgerService::adjust`
  - `Admin\PlatformEarningsService::summary`

**Member API.**
- Base paths: `/api/v1` and `/api/mobile/v1`; routes are in `routes/api/member.php`.
- Earnings:
  - `GET /host/earnings/overview`, `/statistics`, `/chart`, `/transactions`
- Withdrawals:
  - `GET /host/withdrawals/eligibility`
  - `GET` and `POST /host/withdrawals`
- Payout account:
  - `GET` and `POST /host/payout-account`
- Plans:
  - `GET /host/plans`, `/host/plans/current`
  - `PUT /host/plans/selection`
- Calls:
  - `POST /calls`
  - `POST /calls/{call}/accept`, `/heartbeat`, `/end`, `/gifts`
  - gift requests
- Agora webhook: `POST /api/v1/agora/notifications`, which handles late-leave reconciliation.

**Admin (`routes/web.php`).**
- Withdrawals:
  - `GET /admin/withdrawals[/{id}]`
  - `GET /admin/withdrawals/{id}/payout-details` (approve permission, MFA, no-store)
  - `PATCH /admin/withdrawals/{id}/status` (MFA)
  - `PATCH /admin/withdrawals/{id}/settlement` (approve permission, MFA)
- Host users:
  - `PATCH /admin/users/{user}/payout-account/verification`
  - `PATCH /admin/users/{user}/earnings-hold`
- Wallets:
  - `GET /admin/wallets[/{id}]`
  - `PATCH /admin/wallets/{wallet}/adjustments`
- Coin economy and plans: `/admin/coin-economy` (settings, preview), `/admin/host-plans/*`.
- Reports: `/admin/dashboard`, `/admin/accounts-analytics`, `/admin/audit-logs`.

## 7. Display consistency (VERIFIED IN SOURCE; runtime comparison NOT TESTED)

All three clients show server values. Differences are presentation only:

- The website always shows 2 decimals (₹12.00). The app drops `.00` on whole amounts (₹12).
- The website never shows the withdrawal minimum, hold days or the transactions list. The app shows the minimum on the withdraw page, a hold note with the number of days, and an activity list from `/host/earnings/transactions`.
- The app divides `host_earnings` by 100 in the activity list. **This is correct**: the server sends signed paise, ledger `units` (`HostEarningsController.php:264`).
- The app's call label key is named `callsCoinsEarned` but prints rupees (`+₹…`). The name is cosmetic.
- Hardcoded numbers that do not reach users:
  - website `src/utils/validation.ts:4` `MINIMUM_WITHDRAWAL = 500`, marked "demo rule". It is dead code, used only by `tests/validation.test.ts`.
  - app loading skeletons show sample values, including plan shares of 50, 60 and 70 % (`host_plans_placeholders.dart`). They appear only while loading.

## 8. Historical documentation and mock behaviour versus current source

| Document claim | Current source | Status |
|---|---|---|
| `docs/host-earnings-api.md:48,78`, `docs/host-earnings-api-architecture.md:13`, `docs/coin-economy-architecture.md:7,11,12` (2026-11-28): "no finalized chat/call commission postings", amounts `null`/unavailable, wallet flows "demo-only" | Commission postings exist for every minute, gift and chat pack. The earnings API returns real totals (`CallBillingTest:363`). | **STALE** |
| `docs/admin-analytics-data-gaps.md:31`: "No coin-to-INR conversion or commission rate is approved" | `coin.inr_per_coin` 0.20 and the 30 % plan share are implemented (owner decision 2026-11-21, `docs/ai/decisions.md:1078`). | **STALE** |
| `docs/ai/decisions.md:91,279,297,608-612` (2026-11-10 and 2026-11-16): no commission ledger; ₹500 minimum is "prototype"; no payout status mutation | A ledger exists. The ₹500 minimum is a real admin setting (50000 paise). Manual settlement (completed or failed with a UTR) exists. | **STALE** |
| `docs/ai/decisions.md:767` (2026-11-19): "no holding period, no reversal on refund" | A 7-day earnings hold and refund/chargeback holds exist. Automatic earnings reversal on refund is still absent; the host is held instead. | **PARTLY STALE** |
| `docs/ai/decisions.md:1105` (2026-11-21): "no admin action yet to verify payout accounts" | Manual verification exists. | **STALE** |
| `luvzy-website/ARCHITECTURE.md:36`, `PROTOTYPE_PARITY.md:21`, `API_INTEGRATION_PLAN.md:18`: withdrawals are "simulations" | The website posts real withdrawal requests to the API. Payout itself is manual outside the system. | **STALE** |
| `luvzy-backend/README.md:40,49`: "approvals are not payouts", "no payout execution" | Still true for automatic payout. Manual settlement now exists. | **PARTLY CURRENT** |
| `docs/ai/decisions.md:1078-1089`, `docs/ai/current-task.md:94`, `docs/payments-and-calls-api.md:42-44,257`: 30 %, ₹0.20, rates 20/30/40 and 40/60/80, manual review | Matches source. | CURRENT |
| `docs/ai/decisions.md:1182` (2026-12-14): gift min 50 / max rules removed; 100-coin reserve and daily caps kept | Matches source. There are no gift min/max checks; catalog price is 1..100000 (`SaveGiftRequest.php:28`); daily caps 2000/1000 (`config/call_gifts.php`). | CURRENT |
| App skeleton data shows 50/60/70 % shares | Placeholder only; the server sends 30 %. | Mock values, not shown after load |
| Website `MINIMUM_WITHDRAWAL = 500` "demo rule" | Dead code; the server enforces the setting. | Mock, unused |

The hold period (7 days) is not documented in any user-facing or operator doc that was found.

## 9. Unresolved financial and operational risks

- **R1. Chat-pack coin value in production (VERIFIED IN SOURCE).**
  - In committed `HEAD` (deployed `main`), a chat pack's host share uses the coin value **at completion**, not at opening (FIN-04).
  - The snapshot fix is in the working tree only, uncommitted. If an admin changes the coin value while packs are open, production pays those packs at the new value until the fix is deployed.
  - Call minutes and gifts are snapshotted in production already.
- **R2. Gross-based share with no fee deduction (business, VERIFIED IN SOURCE).**
  - The company's 70 % carries GST, the gateway fee and Agora cost.
  - If Google Play Billing is adopted (owner decision A1, a 15-30 % fee), the margin shrinks while host pay stays 30 % of gross.
  - This is a business decision, not a defect.
- **R3. Payout is manual (VERIFIED IN SOURCE).**
  - Bank details are not verified automatically (no penny-drop), and admins see full numbers (audited, MFA).
  - Mistyped account numbers or social-engineering risk rests on the reviewing admin.
  - There is no reconciliation against a bank statement in code.
- **R4. Ledger immutability is application-only (VERIFIED IN SOURCE).**
  - There are no database triggers, so anyone with database write access could edit or delete ledger rows unnoticed.
  - Mitigation: restrict DB access; consider triggers or periodic `balance_after` chain checks.
- **R5. Changing `earnings_hold_days` applies retroactively (VERIFIED IN SOURCE).**
  - It changes the pending/withdrawable split of existing balances.
  - Lowering it releases earnings sooner than a later chargeback could recover them.
- **R6. No automatic earnings reversal on refund or chargeback (VERIFIED IN SOURCE).**
  - Hosts are held and admins decide.
  - Money already paid out to a host is not recovered automatically.
  - A late Razorpay refund after the 24 h auto-fail can leave a `clawback_shortfall` (by design).
- **R7. Production configuration is UNKNOWN.**
  - Plan rates, shares, coin value, minimum withdrawal, hold days and `AGORA_PAID_ENFORCEMENT_VERIFIED` could not be read: no production access, and the dev database was deliberately not queried.
  - If the Agora flag is false, paid calls and call earnings are off in production.
- **R8. Unused statuses (VERIFIED IN SOURCE).**
  - `under_review`, `processing` and `cancelled` exist but are never set, and there is no member cancel endpoint.
  - A host cannot withdraw a pending request herself.
- **R9. Stale docs (section 8)** could mislead operators or reviewers.
- **R10. NOT TESTED.**
  - No runtime cross-client comparison of the same host's figures.
  - No device or live Agora paid-call run in this session.
  - `CallLateLeaveReconciliationTest` and the website and app earnings test suites were not run in this session (the backend set above and the MySQL race suite were).
- **R11. Short call refund: receivable and preview abuse (2026-12-24, VERIFIED IN SOURCE).**
  - If the host already withdrew minute 1's earning, the amount becomes a receivable, recovered from later earnings. Same as unstarted-minute refunds.
  - A caller can make short paid calls to see a host for free. This is bounded to 3 per caller per day. Each one costs the host minute-1 earning.
  - Monitor: alert rule `host_short_paid_calls_24h` (10 calls of 10 s or less in 24 h) flags hosts with many such calls.

## 10. Owner questions

1. Confirm the production values for plan shares, rates, coin value, minimum withdrawal, hold days and `AGORA_PAID_ENFORCEMENT_VERIFIED` (R7).
2. Approve deploying the uncommitted FIN-04 chat snapshot fix (R1).
3. Should host share stay on gross revenue if Play Billing fees apply (R2)?
4. Should a penny-drop or provider payout (for example RazorpayX) replace manual payout (R3)?
5. Should hosts be able to cancel a pending withdrawal (R8)?
