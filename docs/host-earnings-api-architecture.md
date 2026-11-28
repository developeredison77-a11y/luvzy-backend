# Host Earnings and Withdrawal API: Existing Architecture and Gaps

## Existing sources

- REST routes are versioned under `/api/v1` in `routes/api.php` and use Sanctum for user authentication. Host plan endpoints identify hosts by `users.is_paid_host`, active account status, and `user_profiles.account_type = girl`.
- `wallet_accounts` and immutable `wallet_ledger_entries` provide integer unit balances. The existing finance wallet denomination is `INR_PAISE`; there is no separate host earnings table or balance.
- Existing admin withdrawal review uses `withdrawal_requests`, encrypted per-request payout snapshots, immutable status history, and an audited `pending -> approved|rejected` transition. Approval is review only and does not transfer funds.
- Coin economy settings are effective-dated revisions. `finance.minimum_settlement_minor` is the configured withdrawal minimum when its settings migration and seed have been installed.
- `users.is_verified` is profile/account verification. It is not payout-account or bank verification.

## Missing dependencies and financial limits

- No finalized chat, audio, video commission events or host earnings postings exist. The wallet ledger's current writer is admin adjustment only. It cannot establish interaction earnings, lifetime commission, or interaction-based growth.
- No provider-verified payout account workflow exists. Existing payout data is a request snapshot, and demo snapshots exist. No KYC/bank provider or payout transfer integration exists.
- No Razorpay payment/refund or Agora usage reconciliation source is available to derive host revenue or interaction costs.
- The app timezone is UTC. Reporting periods use an explicit `Asia/Kolkata` financial calendar and convert boundaries to UTC for timestamp queries.

## Safe API boundary

- Earnings balance reads only the authenticated host's active `earnings` wallet in `INR_PAISE`. It does not convert coins to INR and does not describe admin adjustments as interaction earnings.
- Interaction statistics and charts are marked unavailable until finalized interaction earning events exist. The adjustment history exposes only the authenticated host's own ledger rows and labels them as adjustments.
- Withdrawal requests reserve existing wallet funds through an atomic ledger debit and are copied into the existing admin review workflow. Rejection releases that reservation idempotently. Approval remains review-only. No payout is marked completed without a separately evidenced settlement workflow.
- Host payout details are stored encrypted and returned masked. New or changed accounts stay pending; no unverified bank account may be used for a withdrawal.
- Host financial API success and exception responses use private no-store headers to prevent intermediary caching of balances and payout state.

## Deployment notes

Apply the new additive migrations during a planned deployment. Ensure the existing wallet/withdrawal and coin-revenue-settings migrations are installed and seed the minimum setting before enabling requests. Existing hosts need an active INR-paise earnings wallet and an authorized payout-account verification workflow; no balance or account is fabricated by this API.
