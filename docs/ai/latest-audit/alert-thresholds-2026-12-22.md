# Alert, flag and limit thresholds (2026-12-22)

IMPORTANT: none of these values is validated against production traffic. There is no production incident data behind them. Every money
figure below is derived from seeders and config (dev/staging economy), then reasoned about in rupees and call minutes. Treat the values
as sensible initial settings to be re-checked after 2-4 weeks of real traffic. All alerts stay monitoring-only: nothing here suspends an
account, blocks a withdrawal, freezes a balance or changes a business rule.

## Economy used for the reasoning (seed/config derived, not production)

- Coin value for host earnings: INR 0.20 per coin (`CoinRevenueSettingsSeeder`, `coin.inr_per_coin`). Commission 30% on all three
  seeded plans, so the host keeps about INR 0.14 per coin (`HostCallPlanSeeder`).
- Member price per coin from the 12 packs (`CoinPackageSeeder`): INR 9 / 99 coins (0.09, welcome offer), INR 0.40 to 0.50 per coin for
  packs of 200 coins and up (for example INR 899 / 2000, INR 7999 / 20000, INR 39999 / 100000 = 0.40).
- Call rates per minute (plans): Friendly audio 20 / video 40, Standard 30 / 60, Premium 40 / 80 coins.
- Gifts (`GiftCatalogSeeder`): 5 to 500 coins; at most 50 gifts per call (not changed).
- Worked numbers: 5000 coins = INR 1000 at the host-earnings value (INR 2000 to 2250 at pack prices), host earns about INR 700 from it.
  In call minutes: 62 min Premium video, 83 min Standard video, 125 min Friendly video, 250 min Friendly audio. A heavy legitimate day
  of 2 hours of Premium video with one host is 9600 coins; 2 hours of Standard video is 7200.
- Host earning rate: Premium video is about INR 11.2 per minute, so INR 5000 in a day is about 7.4 hours of Premium video (or
  1 hour of video plus about 36 crowns of 500 coins).

## Changed values

| Rule | Old | New | Why |
|---|---|---|---|
| `pair_coins_24h` threshold (`FRAUD_PAIR_COINS_THRESHOLD`) | 5000 | 10000 | 5000 coins is 83 min of Standard video: ordinary for a loyal member and one favourite host, so it would fire on normal heavy use. 10000 is above 2 h of Premium video and about 20 crowns; still INR 4000+ at pack prices from one member to one host. Concentration over time stays covered by the 7-day share rule and the earnings spike rule. |
| `host_single_payer_share_7d` min_total_coins (`FRAUD_SINGLE_PAYER_MIN_TOTAL_COINS`) | 3000 | 5000 | At launch most hosts have one or two fans, so 80% from one payer at only 3000 coins (INR 420 host earnings) is the normal case. 5000 coins keeps it a concentration signal, not a small-host signal. |

## Full inventory

Type: ALERT = PaymentAlert row plus log, monitoring only. FLAG = approval-panel flag needing an audited acknowledgement. LIMIT = business
or abuse limit. RESTRICTION = existing temporary pause of new coin orders (not an alert).

| Rule | Location | Value | Env var | Type | Rationale / note |
|---|---|---|---|---|---|
| pair_coins_24h | `config/fraud.php` host_gift_alerts | 10000 coins / 24 h (was 5000) | `FRAUD_PAIR_COINS_THRESHOLD`, `FRAUD_PAIR_COINS_ENABLED` | ALERT | see above |
| host_single_payer_share_7d | `config/fraud.php` | min 5000 coins (was 3000), 80% one payer, 95% top two | `FRAUD_SINGLE_PAYER_MIN_TOTAL_COINS`, `FRAUD_SINGLE_PAYER_SHARE_PERCENT`, `FRAUD_TOP_TWO_PAYERS_SHARE_PERCENT`, `FRAUD_SINGLE_PAYER_ENABLED` | ALERT | percents kept: they only matter once the volume floor is passed |
| new_payer_to_host | `config/fraud.php` | 1500 coins / 24 h, account younger than 7 days, first time pair | `FRAUD_NEW_PAYER_THRESHOLD`, `FRAUD_NEW_PAYER_ACCOUNT_AGE_DAYS`, `FRAUD_NEW_PAYER_ENABLED` | ALERT | UNCHANGED. 1500 coins is 25 min of Standard video, about INR 600+ bought by a week-old account for one host. A typical first purchase (INR 99 to 499 = 200 to 1000 coins) stays below it. Good early account-farming signal. |
| host_earnings_spike | `config/fraud.php` | at least INR 5000 (500000 paise) in 24 h and 5x the previous 7-day daily average | `FRAUD_EARNINGS_SPIKE_MIN_PAISE`, `FRAUD_EARNINGS_SPIKE_MULTIPLIER`, `FRAUD_EARNINGS_SPIKE_ENABLED` | ALERT | UNCHANGED. INR 5000 is about 7.4 h of Premium video, so it is rarely noisy. Lowering to about INR 3000 is plausible but unsupported without real data. |
| failed_orders_24h | `config/services.php` razorpay.alerts (default also in `PaymentAnomalyService::RULES`) | 5 / 24 h | `RAZORPAY_ALERT_FAILED_24H` | ALERT | unchanged; card testing or a member stuck on a bad card |
| orders_1h | same | 10 / hour | `RAZORPAY_ALERT_ORDERS_1H` | ALERT | unchanged; below the order-burst pause at 15 so the alert comes first |
| credited_amount_24h | same | INR 10,000 (1000000 minor) / 24 h | `RAZORPAY_ALERT_AMOUNT_24H_MINOR` | ALERT | unchanged; note one INR 23,999 or INR 39,999 pack alone fires it (a large-purchase review signal, expected to be rare) |
| signature_failures_1h | same | 3 / hour | `RAZORPAY_ALERT_SIGNATURE_FAILURES_1H` | ALERT | unchanged |
| recharge_frequency_24h | `config/services.php` razorpay.fraud (defaults also in `PaymentAnomalyService::MONITORING_DEFAULTS`) | 6 paid purchases / 24 h | `RAZORPAY_FRAUD_RECHARGE_THRESHOLD` | ALERT | unchanged |
| spend_after_large_credit | same | credit >= 5000 coins, 80% spent within 15 min | `RAZORPAY_FRAUD_SPEND_LARGE_CREDIT_COINS`, `_WINDOW_MINUTES`, `_PERCENT` | ALERT | unchanged; one alert per purchase credit for ever |
| refunds_disputes_90d | same | 3 / 90 days | `RAZORPAY_FRAUD_REFUNDS_THRESHOLD` | ALERT | unchanged |
| admin_adjustment_volume / large | same | 10 per day per admin / 10000 units | `RAZORPAY_FRAUD_ADMIN_VOLUME_THRESHOLD`, `RAZORPAY_FRAUD_ADMIN_LARGE_UNITS` | ALERT | unchanged; internal control |
| reversal_after_payout | `app/Services/Wallet/EarningsHoldService.php` (`RULE_REVERSAL_AFTER_PAYOUT`) | any occurrence | none | ALERT | event rule, no threshold |
| captured_after_expiry | `CoinPurchaseService` | any occurrence | none | ALERT (pinned until reviewed) | event rule |
| signature_failures pause | `config/services.php` razorpay.fraud | 5 failures, 60 min cooldown | `RAZORPAY_FRAUD_SIGNATURE_*` | RESTRICTION | NOT TOUCHED. See finding below. |
| order_burst pause | same | 15 orders, 30 min cooldown | `RAZORPAY_FRAUD_ORDER_BURST_*` | RESTRICTION | NOT TOUCHED. See finding below. |
| failed_payments pause | same | off by default (8 failures) | `RAZORPAY_FRAUD_FAILED_PAYMENTS_*` | RESTRICTION | off |
| Withdrawal approval flags | `app/Services/Admin/WithdrawalRiskPresenter.php` constants | NEW_ACCOUNT_DAYS 7, RECENT_PURCHASE_DAYS 7, RECENT_PURCHASE_MIN_SHARE_PERCENT 30, NEW_ACCOUNT_MIN_SHARE_PERCENT 20, YOUNG_PAYERS_AGGREGATE_PERCENT 30, MIN_SHARE_PERCENT 10, TOP 5, DEFAULT_DAYS 90, caps MAX_PAYERS 1000, WALK_ENTRIES 5000, WALK_REWARDS 20 | none (constants) | FLAG | NOT CHANGED this round (another change depends on it). Recommendation: keep as is for launch; after real traffic check how many approvals carry each flag. If more than about a third of approvals show a share flag, raise the 30/20 percents or move them into config. Constants cannot be tuned without a deploy, so moving them to config is a good follow-up. |
| OTP limits | `config/auth.php` | phone 10/h, global 20000/h (warns at 80%), per requester 20/day, all numbers per IP 500/day, failed 10, daily ceiling 50, brake 10 | `OTP_*` | LIMIT | Not touched (abuse and cost limits; someone else owns this file). The global limit logs a warning at 80%. |
| Call gifts | `config/call_gifts.php` | per call max 50 gifts, reserve 100 coins, request TTL 60 s, cooldown 20 s | `CALL_GIFT_*` | LIMIT | business limits, not touched |
| Earnings hold | `config/earnings.php` | 7 days | `EARNINGS_HOLD_DAYS` | LIMIT | business rule, not touched |
| Referral risk | `config/referrals.php` | only the HMAC signal key; the qualification rules live in code | `REFERRAL_SIGNAL_KEY` | LIMIT | not touched |
| Consistency audit | `app/Console/Commands/AuditPaymentConsistency.php` | count based: any discrepancy is an error, the economy-margin warning is informational | none | ALERT (console) | no numeric threshold to tune |

## De-duplication (checked, no code change needed)

`PaymentAnomalyService::record()` keeps one alert per rule, user (the host) and window: while an open or acknowledged alert was last
seen inside the window, a repeat only refreshes it (count and last_seen_at; no new row, no new log line). A resolved alert stays resolved
until the count gets worse than what was resolved or the window passes. Per-credit rules are keyed to the purchase. Tests added in
`tests/Feature/Fraud/HostGiftAlertsTest.php`: resolved alert not re-raised unless worse, repeated scans keep one alert for each rule,
and the shipped defaults are pinned. Residual noise: a persistent pattern that a reviewer resolves is raised again after one window (24 h
or 7 days). That is intended ("still happening"), but watch it after launch.

## Deliberately not changed, and why

- `WithdrawalRiskPresenter` constants: another change depends on them; recommendation only (table above).
- `new_payer_to_host`, `host_earnings_spike`, the share percents: no evidence either way; moving them without real data would be a guess.
- All Razorpay alert thresholds: `config/services.php` was outside this round's scope, and the values are consistent with the economy.
- OTP, call gift, earnings hold and referral limits: business or cost limits, not alerts.
- Gifts have no spend cap by owner decision; the alerts are review signals only.

## Finding for the owner

`config/services.php` razorpay.fraud has `signature_failures` (5 failures, 60 min) and `order_burst` (15 orders, 30 min) enabled by default.
They pause NEW coin orders for a member (reversible by an admin; they never touch balances). They are existing behaviour, but they act
automatically on thresholds that are not validated on production traffic. Consider turning them off (`RAZORPAY_FRAUD_SIGNATURE_ENABLED=false`,
`RAZORPAY_FRAUD_ORDER_BURST_ENABLED=false`) for launch, to keep everything monitoring-only. Not changed here.

## Validate after launch (2-4 weeks of real traffic)

1. Count of PaymentAlert rows per rule per week, and the share resolved as "no issue". A rule with more than about 5 alerts a day, or
   mostly false positives, needs a higher threshold; a rule with zero alerts needs a check that it can still fire.
2. Distribution of coins per (member, host) per day: p50, p95, p99. Set `pair_coins_24h` near p99.5 of ordinary pairs.
3. Distribution of host weekly coins and top-payer share. Check what share of hosts under 5000 coins/week have one payer above 80%.
4. Daily host earnings: p95 and p99, to set the `host_earnings_spike` floor (INR 5000 now) and the 5x multiplier.
5. First-purchase and first-week spend per new account, for `new_payer_to_host` (1500 coins).
6. Which of these alerts preceded a real withdrawal problem or a confirmed abuse case (the only real validation).
7. Withdrawal approval flags: how many approvals carry each `WithdrawalRiskPresenter` flag, and how many were acknowledged without issue.
8. Order pauses (signature_failures, order_burst): how many members were paused and how many were genuine.
9. OTP: peak hourly SMS sends against the 20000 global limit and the 80% warnings; the per-IP 500/day against carrier NAT.
