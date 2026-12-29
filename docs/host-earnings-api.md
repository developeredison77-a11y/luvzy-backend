# Host Earnings and Withdrawal API

All routes use `/api/v1`, Sanctum authentication, and the existing eligible-host rule: paid host, active account, and `girl` profile. Responses use the project's JSON `data` wrapper. Amounts in the withdrawal APIs are INR decimal strings; wallet ledger transaction values are integer paise.

All host financial responses, including authentication, validation, and throttling errors, use `Cache-Control: private, no-store, max-age=0` and `Pragma: no-cache`.

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/host/earnings/overview` | Own earnings-wallet balance, withdrawal minimum/status, and availability flags |
| GET | `/api/v1/host/earnings/statistics` | Finalized interaction-earnings period contract |
| GET | `/api/v1/host/earnings/chart?period=7d\|30d\|month` | Local calendar date points, including dates with no values |
| GET | `/api/v1/host/earnings/transactions?type=all\|chat\|audio\|video\|adjustment&group=call` | Paginated, owner-scoped finalized adjustment history; interaction records unavailable. With `group=call` each call is one row (`transaction_id` `call:{id}`, `minutes`, `earned_paise`, `reduced_paise` (reversed and recovered minutes), `duration_seconds`, `last_activity_at`; `host_earnings`/`finalized_amount` = net), ordered by the call's first entry; gift, chat and adjustment entries stay single rows. Without `group` the response is unchanged. |
| GET | `/api/v1/host/withdrawals/eligibility` | Server-side eligibility checks |
| POST | `/api/v1/host/withdrawals` | Idempotently reserve INR-paise wallet balance and submit for existing admin review |
| GET | `/api/v1/host/withdrawals?status=&date_from=&date_to=&page=&per_page=` | Paginated own withdrawal history |
| POST | `/api/v1/host/withdrawals/{id}/cancel` | Cancel own `pending` request; the reserved amount returns to the available balance (also `/api/mobile/v1/...`) |
| GET | `/api/v1/host/payout-account` | Own masked payout account |
| POST | `/api/v1/host/payout-account` | Create/update own bank payout account; every change resets verification to pending |

Read endpoints accept a Sanctum bearer token or the existing stateful Sanctum session. All host endpoints return 403 for an authenticated non-host or inactive/non-female host. Unauthenticated calls return 401. The API accepts no host ID; every query is scoped to the authenticated user.

## Response examples

### Overview with missing interaction event source

```json
{
  "data": {
    "currency": "INR",
    "withdrawable_balance": "<available INR amount or null>",
    "available_balance": "<available INR amount or null>",
    "pending_earnings": null,
    "reserved_withdrawals": "<reserved INR amount>",
    "lifetime_earnings": null,
    "total_withdrawn": "<completed withdrawal total>",
    "earnings_data_available": false,
    "coin_display": null,
    "withdrawal": {
      "minimum_amount": "<configured INR minimum or null>",
      "currency": "INR",
      "is_eligible": false
    }
  }
}
```

Statistics use the keys `today`, `this_week`, and `this_month`; each amount, comparison amount, and growth percentage is `null` with `status: unavailable` until finalized interaction commission ledger events are implemented. Chart points include every local date in the selected range and have `earnings_amount: null` while unavailable. This avoids presenting a fabricated zero or growth rate.

### Withdrawal request

```http
POST /api/v1/host/withdrawals
Authorization: Bearer <sanctum-token>
Content-Type: application/json
```

```json
{
  "amount": "500.00",
  "payout_account_id": 12,
  "idempotency_key": "host-withdrawal:client-request-identifier",
  "expected_service_fee_basis_points": 500,
  "expected_handling_charge": "0.00"
}
```

`expected_service_fee_basis_points` (integer 0 to 10000) and `expected_handling_charge` (decimal string, same format as `withdrawal_fee.handling_charge`) are optional. Send the values shown to the host. If either differs from the server's rates for this host at creation time, the request returns 422 `errors.amount` (`The withdrawal fee has changed. Review the new amount and submit again.`) and nothing is created or reserved. They are only compared, never used in the calculation. Omit them to skip the check. A replay of an already created request with the same idempotency key returns the original request.

**Service fee fields.** `GET /api/v1/host/withdrawals/eligibility` returns `withdrawal_fee`: `service_fee_basis_points`, `service_fee_percent`, `handling_charge` and `rounding` (`half_up_paise`); all zero when no fee applies. Every withdrawal resource returns `gross_amount` (same as `amount`, reserved from the balance), `service_fee_percent`, `service_fee_amount`, `handling_charge_amount`, `net_amount` (transferred to the host) and `fee_applied`. These are fixed at creation. Overview returns `total_paid_out`: the net amounts of `completed` requests (`total_withdrawn` stays gross).

The account must belong to the authenticated host and be verified by an authorized manual process. `pending`, `under_review`, and `approved` requests remain reserved. Existing admin review may approve or reject. Rejection releases the reservation once. Approval does not initiate payout. This deployment has no payout transfer or verified completion workflow; completed status and settlement references are therefore not exposed as a host action.

Successful submission returns HTTP 201 with a `data` object containing `id`, `reference`, decimal `amount`, `currency`, `status`, `requested_at`, `processed_at` (admin review time), `completed_at` (paid; `completed` only), `cancelled_at`, `suggested_payout_at`, `settlement_reference` (bank UTR; `completed` only), masked `payout_method`, `host_message`, `rejection_reason`, and `can_cancel`. Duplicate submissions with the same key and identical host/amount/account return the original request without another debit; reusing a key with different values returns 422.

**Instant eligibility (2026-12-21).** Fresh earnings are withdrawable immediately: the old 7-day maturation no longer reduces `withdrawable_balance`/`available_balance`, so `pending_earnings` and `pending_balance` are always `"0.00"` and `pending_next_release_at` is `null` (kept for older clients). The remaining gates are unchanged: minimum amount, verified host, verified payout account and the refund/chargeback earnings review hold (`earnings_held_at`). The admin setting `finance.earnings_hold_days` is now only an informational suggested payout window: overview and eligibility return `payout_target_days` (int, same value as the legacy `earnings_hold_days`), and every withdrawal resource returns `suggested_payout_at` (ISO 8601, `requested_at` + the payout days in force when the request was created; fixed at creation and never changed by later setting changes, so `payout_target_days` only describes new requests; legacy requests without a stored value fall back to `requested_at` + the current setting; `null` without `requested_at`). It is for tracking only: it never blocks, delays or expires a request, and admins may approve, reject or settle at any time.

`host_message` is an optional note an administrator writes for the host (max 500 characters) when a request is rejected or its payout fails; it is `null` for every other status or when no note was written. `rejection_reason` mirrors `host_message` when `status` is `rejected` and is `null` otherwise. The administrator's internal review reason is never returned by this API. `can_cancel` is `true` only while `status` is `pending`.

### Cancel a withdrawal request

```http
POST /api/v1/host/withdrawals/{id}/cancel
Authorization: Bearer <sanctum-token>
```

No body. Only the owner can cancel, and only while the request is `pending`. The request moves to `cancelled`, `cancelled_at` is set, and the reserved amount goes back to the earnings wallet exactly once (`available_balance` rises and `reserved_withdrawals` falls by the amount; `total_withdrawn` is unchanged).

| Result | Meaning |
|---|---|
| 200 `{"data": <withdrawal>, "toast": {...}}` | Cancelled now, or already cancelled by the host (idempotent: no second release, no new history row) |
| 401 | Not signed in |
| 403 | Not a verified host (a verified host who has not accepted the current Host Terms may still cancel) |
| 404 `{"message": "Not found."}` | No such request, or it belongs to another host |
| 422 `errors.withdrawal` | `This withdrawal request can no longer be cancelled.` for any status other than `pending` or `cancelled` |
| 429 | More than 10 cancel attempts per minute |

Payout account submission accepts `account_holder_name`, `bank_name`, a 9–18 digit `account_number`, and Indian `ifsc_code`. Its response includes account ID, holder/bank name, masked account number, IFSC, verification status, and verification timestamp. The raw account number is never returned.

Withdrawal and earnings transaction history filters are `status`, `date_from`, `date_to`, `page`, and `per_page`; earnings transactions also accept `type`. Date parameters use `YYYY-MM-DD` in the reporting timezone. Pagination follows Laravel's `data`, `current_page`, `per_page`, `last_page`, and `total` metadata. Withdrawal statuses currently supported by the shared review/history model are `pending`, `under_review`, `approved`, `processing`, `completed`, `rejected`, `cancelled`, and `failed`; this API creates `pending`, the host can move it to `cancelled`, and admin review transitions it to `approved` or `rejected` (an approved request is then settled as `completed` or `failed`).

Validation failures use HTTP 422 with Laravel's `errors` object. Non-host access returns 403. Withdrawal submission is limited to 6 requests per minute and cancellation to 10 per minute. `per_page` defaults to 20 and is capped at 100.

## Data availability and financial meaning

The present `wallet_ledger_entries` writer records admin adjustments only. There are no finalized chat/call commission postings, refunds, or provider reconciliation events. Consequently overview lifetime/pending interaction earnings and statistics/chart amounts return `null` with `earnings_data_available: false`; chart dates are returned with null amounts. `type=adjustment` exposes only the authenticated host's own ledger adjustments. Values are never derived from coin balances or today's coin conversion.

`available_balance` and `withdrawable_balance` read the active `earnings` wallet denominated `INR_PAISE`; withdrawals atomically debit this wallet. The `reserved_withdrawals` field is informational and must not be subtracted a second time from the wallet balance. The configured `finance.minimum_settlement_minor` setting must exist; absence blocks withdrawal eligibility.

Payout account fields use Laravel encryption-at-rest casts. API responses expose no account number, only a last-four mask. Submitted/changed account details remain pending because no bank/KYC verification provider or admin verification flow exists. `users.is_verified` is profile verification and is an additional eligibility gate, not proof of bank verification.

Financial reporting periods use `Asia/Kolkata` local calendar dates. Existing ledger timestamps are interpreted in UTC for querying.
