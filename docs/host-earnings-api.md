# Host Earnings and Withdrawal API

All routes use `/api/v1`, Sanctum authentication, and the existing eligible-host rule: paid host, active account, and `girl` profile. Responses use the project's JSON `data` wrapper. Amounts in the withdrawal APIs are INR decimal strings; wallet ledger transaction values are integer paise.

All host financial responses, including authentication, validation, and throttling errors, use `Cache-Control: private, no-store, max-age=0` and `Pragma: no-cache`.

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/host/earnings/overview` | Own earnings-wallet balance, withdrawal minimum/status, and availability flags |
| GET | `/api/v1/host/earnings/statistics` | Finalized interaction-earnings period contract |
| GET | `/api/v1/host/earnings/chart?period=7d\|30d\|month` | Local calendar date points, including dates with no values |
| GET | `/api/v1/host/earnings/transactions?type=all\|chat\|audio\|video\|adjustment` | Paginated, owner-scoped finalized adjustment history; interaction records unavailable |
| GET | `/api/v1/host/withdrawals/eligibility` | Server-side eligibility checks |
| POST | `/api/v1/host/withdrawals` | Idempotently reserve INR-paise wallet balance and submit for existing admin review |
| GET | `/api/v1/host/withdrawals?status=&date_from=&date_to=&page=&per_page=` | Paginated own withdrawal history |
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
  "idempotency_key": "host-withdrawal:client-request-identifier"
}
```

The account must belong to the authenticated host and be verified by an authorized manual process. `pending`, `under_review`, and `approved` requests remain reserved. Existing admin review may approve or reject. Rejection releases the reservation once. Approval does not initiate payout. This deployment has no payout transfer or verified completion workflow; completed status and settlement references are therefore not exposed as a host action.

Successful submission returns HTTP 201 with a `data` object containing `id`, `reference`, decimal `amount`, `currency`, `status`, `requested_at`, `processed_at`, `completed_at`, `settlement_reference`, masked `payout_method`, and `rejection_reason`. Duplicate submissions with the same key and identical host/amount/account return the original request without another debit; reusing a key with different values returns 422.

Payout account submission accepts `account_holder_name`, `bank_name`, a 9–18 digit `account_number`, and Indian `ifsc_code`. Its response includes account ID, holder/bank name, masked account number, IFSC, verification status, and verification timestamp. The raw account number is never returned.

Withdrawal and earnings transaction history filters are `status`, `date_from`, `date_to`, `page`, and `per_page`; earnings transactions also accept `type`. Date parameters use `YYYY-MM-DD` in the reporting timezone. Pagination follows Laravel's `data`, `current_page`, `per_page`, `last_page`, and `total` metadata. Withdrawal statuses currently supported by the shared review/history model are `pending`, `under_review`, `approved`, `processing`, `completed`, `rejected`, `cancelled`, and `failed`; this API creates `pending`, existing admin review transitions it to `approved` or `rejected`.

Validation failures use HTTP 422 with Laravel's `errors` object. Non-host access returns 403. Withdrawal submission is limited to 6 requests per minute. `per_page` defaults to 20 and is capped at 100.

## Data availability and financial meaning

The present `wallet_ledger_entries` writer records admin adjustments only. There are no finalized chat/call commission postings, refunds, or provider reconciliation events. Consequently overview lifetime/pending interaction earnings and statistics/chart amounts return `null` with `earnings_data_available: false`; chart dates are returned with null amounts. `type=adjustment` exposes only the authenticated host's own ledger adjustments. Values are never derived from coin balances or today's coin conversion.

`available_balance` and `withdrawable_balance` read the active `earnings` wallet denominated `INR_PAISE`; withdrawals atomically debit this wallet. The `reserved_withdrawals` field is informational and must not be subtracted a second time from the wallet balance. The configured `finance.minimum_settlement_minor` setting must exist; absence blocks withdrawal eligibility.

Payout account fields use Laravel encryption-at-rest casts. API responses expose no account number, only a last-four mask. Submitted/changed account details remain pending because no bank/KYC verification provider or admin verification flow exists. `users.is_verified` is profile verification and is an additional eligibility gate, not proof of bank verification.

Financial reporting periods use `Asia/Kolkata` local calendar dates. Existing ledger timestamps are interpreted in UTC for querying.
