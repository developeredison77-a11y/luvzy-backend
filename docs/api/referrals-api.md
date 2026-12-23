# Referrals API (members)

Boys only. A member shares a personal code or link; when a friend signs up with it (as a new boy account) and then spends the programme threshold on coins, the member earns bonus coins. Girls get `403`.

Reachable on both surfaces: `/api/v1/referrals` and `/api/mobile/v1/referrals` (route `api.referrals.show`, throttles `api` and `30,1,referrals`).

## GET /referrals

Query: `page` (1-500, default 1) pages the `referrals` list (20 per page).

The member's code is created on the first call and never changes.

```json
{
  "code": "7K3M9QXD",
  "share_url": "https://<site>/register?ref=7K3M9QXD",
  "qr": { "size": 29, "rows": ["1111111010..."] },
  "program": { "threshold_minor": 50000, "reward_coins": 500, "currency": "INR" },
  "totals": { "invited": 3, "qualified": 1, "coins_earned": 500 },
  "referrals": {
    "data": [
      { "id": 12, "name": "Arjun K.", "joined_at": "2026-12-20T10:00:00.000000Z", "spent_minor": 20000, "progress_percent": 40, "status": "in_progress" }
    ],
    "current_page": 1, "last_page": 1, "per_page": 20, "total": 3
  },
  "rewards": [
    { "id": 5, "referral_id": 9, "name": "Rahul M.", "coins": 500, "status": "credited", "at": "2026-12-20T10:00:00.000000Z" }
  ]
}
```

- `share_url`: `{REFERRAL_SHARE_BASE_URL}/register?ref={code}`.
- `qr`: modules of a QR code (error correction M) that encodes `share_url`. `rows` are `size` strings of `size` characters, `1` is a dark module. There is no quiet zone; clients add 4 modules.
- `program.threshold_minor`: amount in paise a friend must have paid; `reward_coins`: coins per friend.
- `totals.qualified`: friends whose reward is credited right now ("Rewards earned"). Held, voided and reversed rewards do not count.
- `totals.coins_earned`: coins credited minus coins taken back by reversals.
- `referrals[].name`: first name plus the initial of the last name. Phone numbers and full surnames are never returned.
- `referrals[].spent_minor`: amount counted so far, capped at `threshold_minor`; `progress_percent` is 0-100.
- `referrals[].status`: `in_progress`, `reward_earned`, `under_review`, `not_eligible`, `reversed`.
- `rewards`: the latest 50, newest first. `status`: `credited`, `pending_review`, `voided`, `reversed`. `at` is the credit time, else the rejection time (`voided`), else the creation time (under review). Every reward starts as `pending_review` and is credited only when an admin approves it; `voided` means "not approved" (shown to the member as "Not approved", the admin's reason is never exposed).

Errors: `401` unauthenticated; `403` `{message}` (`errors.referrals.boys_only`) for non-boy accounts; `422` invalid `page`; `429` rate limited.

Realtime: the member page-update event carries resource `referrals` (and `wallet` on a credit or reversal); refetch on it.

## Sign-up

`POST /auth/register` (all three register routes) accepts an optional `referral_code` (string, max 32). Clients send it only for boy accounts. Any problem with the code returns the same generic `422` on `referral_code`; too many wrong attempts return `429`. A successful `201` carries no referral information.
