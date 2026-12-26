# Wallet, Razorpay coin purchases and Agora calls — API contract

> Operator guide (setup, env vars, Dashboard, webhooks, refunds, Play readiness): [razorpay-integration.md](razorpay-integration.md)

Status: contract for the 2026-11-19 implementation. All routes are under `/api/v1`, require
`auth:sanctum` (website: Sanctum session cookie + `X-XSRF-TOKEN`; app: `Authorization: Bearer`),
and return JSON. Validation errors use Laravel's `{message, errors:{field:[...]}}` shape.
Server toasts may be attached as `toast` by the existing `AttachApiActionToast` middleware.

Credentials are environment-only (never committed):

| Variable | Purpose |
|---|---|
| `RAZORPAY_KEY_ID` | Public key id sent to Checkout (`rzp_test_...` in test mode) |
| `RAZORPAY_KEY_SECRET` | Server-only; order API auth and payment signature HMAC |
| `RAZORPAY_WEBHOOK_SECRET` | Server-only; webhook signature HMAC |
| `RAZORPAY_BUSINESS_NAME` | Checkout display name (default `Luvzy`) |
| `AGORA_APP_ID` | Agora project App ID (public, sent to clients) |
| `AGORA_APP_CERTIFICATE` | Server-only; AccessToken2 signing |
| `AGORA_TOKEN_TTL_SECONDS` | RTC token lifetime (default 3600) |
| `CALL_RING_TIMEOUT_SECONDS` | Unanswered ring timeout (default 45) |
| `CALL_HEARTBEAT_INTERVAL_SECONDS` | Client heartbeat cadence (default 15) |
| `CALL_HEARTBEAT_STALE_SECONDS` | Participant considered disconnected after (default 60) |

When Razorpay or Agora credentials are missing the feature reports itself disabled
(`payments.enabled=false`, `calls/config enabled=false`) and mutating endpoints return
`503 {"message": "..."}`. Clients must show their existing "unavailable" state, never simulate.

## Ledger reference types

| reference_type | wallet | direction | meaning |
|---|---|---|---|
| `coin_purchase` | coins | credit | Razorpay purchase credited (key `coin-purchase:{purchase_id}`) |
| `coin_purchase_refund` | coins | debit | Clawback after a Razorpay refund (key `coin-purchase:{id}:refund:{refund_id}`) |
| `call_minute` | coins | debit | One prepaid call minute (key `call:{id}:minute:{n}`) |
| `call_minute_earning` | earnings | credit | Host share of that minute (key `call:{id}:minute:{n}:earning`) |
| `chat_message_allowance` | coins | debit | One chat message package: paid automatically when a boy sends with no message left, or bought manually |
| `chat_extension_earning` | earnings | credit | Host share of a chat message package (key `chat-extension:{grant_id}:earning`) |
| `spotlight_booking` / `spotlight_refund` | coins | debit / credit | Existing Spotlight flows |
| `admin_adjustment` | any | any | Existing admin adjustments |

Host share = coins x `coin.inr_per_coin` x plan `commission_percentage` (snapshot at interaction
start), rounded half-up to a paisa (`App\Services\Wallet\HostEarningsCreditService`). Only paid
hosts (`users.is_paid_host`) accrue earnings.

## Wallet

### `GET /wallet`
```json
{"data":{"balance":610,"unit":"COIN","payments":{"enabled":true,"provider":"razorpay","mode":"test","dummy_enabled":false,"platform":"website","unavailable_reason":null}}}
```
`mode` is `test` when the key id starts with `rzp_test_`, `live` for `rzp_live_`, `null` when disabled.
A coin wallet is created on first access if the member has none.

### `GET /wallet/packages`
Active packages inside their availability window, ordered by `display_order`, `id`.
```json
{"data":[{"id":1,"code":"STARTER","name":"Starter","coins":100,"bonus_coins":10,"total_coins":110,
  "price_minor":2000,"price":"20.00","currency":"INR","label":"Popular","image_url":"https://api.example.com/storage/coin-packages/1/0b6f2c1e-5d0a-4c53-9a53-0f4d5b6e7a11.png"}]}
```
`image_url` is the optional pack image an admin uploaded (png, jpg or webp), or `null` (use the built-in art).
It is an absolute, public URL: a plain GET with no auth header, served statically from `/storage`. The file name is random
and new for every upload, so the URL changes whenever the image changes and may be cached indefinitely.

### `GET /wallet/transactions?page=1&per_page=20`
```json
{"data":[{"id":"55","direction":"credit","coins":110,"balance_after":610,"type":"purchase",
  "description":"Coin purchase · Starter","created_at":"2026-11-19T10:00:00+00:00"}],
 "meta":{"current_page":1,"last_page":1,"per_page":20,"total":1},
 "summary":{"total_added":110,"total_spent":0,"transactions":1}}
```
`summary` covers the whole wallet, not just the page. `type` is one of `purchase|refund|call|chat|spotlight|adjustment|other`.

### `POST /wallet/orders` (throttled)
Body: `{"package_id":1,"idempotency_key":"<uuid>"}`. Replaying the same key returns the same order.
`201`:
```json
{"data":{"order":{"id":12,"status":"created","package_name":"Starter","coins":110,"amount_minor":2000,
  "price":"20.00","currency":"INR","created_at":"...","paid_at":null,"failure_reason":null},
 "checkout":{"key":"rzp_test_xxx","order_id":"order_ABC","amount":2000,"currency":"INR","name":"Luvzy",
  "description":"Starter · 110 coins","prefill":{"name":"Asha","contact":"+919999999999"},
  "notes":{"purchase_id":"12"}}}}
```
`503` payments not configured; `422` invalid/inactive package; `502` gateway error (order not created).

### `POST /wallet/orders/{order}/verify`
Body: `{"razorpay_order_id","razorpay_payment_id","razorpay_signature"}` from Checkout's handler.
Server checks `HMAC_SHA256(order_id|payment_id, key_secret)` with `hash_equals`, then fetches the
payment from Razorpay and requires matching order id, amount, currency and `captured` status
(captures an `authorized` payment, only while the order is still uncredited: the credited state is re-checked under the
row lock before capturing). Coins are credited exactly once (shared idempotency key with the webhook).
If the order was already credited by a *different* payment id, nothing is credited or captured; the extra payment id is
recorded on the purchase (`duplicate_payment_ids`, shown in the admin timeline as "Additional payment received") for a
manual refund, and the response still reports the order as `paid`.
`200`: `{"data":{"order":{...,"status":"paid"},"wallet":{"balance":720}}}`.
`202` when the payment is not captured yet: `{"data":{"order":{...,"status":"processing"}}}`.
`422` signature mismatch (order is not credited); `404` order not owned by caller.

### `POST /wallet/orders/{order}/failure`
Body: `{"reason":"cancelled|failed","code":"BAD_REQUEST_ERROR","description":"...","razorpay_payment_id":null}`.
Records the client-side failure/dismissal. Status stays retryable (`created`) unless already paid. The record is marked
`failure_source = member` and shown to admins as "Payment failure reported by member", distinct from gateway-confirmed
failures (`failure_source = gateway`, "Payment failure recorded").

### `GET /wallet/orders` and `GET /wallet/orders/{order}`
Purchase history (paginated, same `meta`) and single-order status for polling.
Order `status`: `created` → `processing` → `paid` | `failed` → `refunded` | `partially_refunded`.

### `POST /payments/razorpay/webhook` (no auth)
Verifies `X-Razorpay-Signature` = `HMAC_SHA256(raw body, webhook_secret)`; deduplicates by
`X-Razorpay-Event-Id` and a hash of the raw body, stores a minimal copy of the event, answers at once and applies it in the
queued `ProcessRazorpayWebhookEvent` job (see `docs/razorpay-integration.md`). Handles `payment.authorized` (server capture),
`payment.captured`, `order.paid` (credit), `payment.failed`
(record), `refund.created` (links the admin refund row), `refund.processed` (clawback up to available balance; shortfall recorded), `refund.failed` and the
`payment.dispute.*` events below. Always `200` for valid, already-processed or ignored events; `400` for a bad
signature or body. `200 {"status":"accepted"}` for a newly stored event, `200 {"status":"duplicate"}` for one already processed.

Event `result` values worth knowing (stored on `payment_webhook_events.result`, shown in the admin timeline):

| result | meaning |
|---|---|
| `credited` | the payment credited the purchase (or already had) |
| `duplicate_payment` | the purchase was already credited by another payment; the extra id is recorded, nothing credited |
| `mismatch` | amount/currency/order differs, or the payment id is already attached to another purchase |
| `refund_of_other_payment` | the refunded payment is not the one that credited the purchase (failed, late-authorized or duplicate payment); no clawback, logged without personal data |
| `deferred_not_credited` | a `refund.processed` arrived before its payment was credited; the event stays unprocessed and the queued job retries it with backoff (reconciliation also re-dispatches stuck events) |
| `refunded` / `refunded_with_shortfall` / `duplicate_refund` | clawback applied / applied with an uncollectable remainder / refund id already applied |
| `refund_failed` | `refund.failed`: the admin's local refund is marked failed and its reserved amount released; coins untouched |
| `dispute_recorded` | a `payment.dispute.*` event was stored on the purchase |

A refund is applied only when `refund.payment_id` equals the purchase's `provider_payment_id`; the order id is
never used to apply a refund.

**Admin refunds.** The local refund row id is sent to Razorpay as `notes.local_refund_id` (together with `purchase_id`
and `admin_id`). `refund.processed` / `refund.failed` find the local row by Razorpay's refund id or by that note, so a
row stuck in `creating`/`unknown` (gateway response lost) is resolved by the webhook: processed rows stop reserving
the amount (no double count in the refundable maths), failed rows release it. Only the local id is kept from the
notes in the stored webhook payload.

**Disputes.** `payment.dispute.created`, `payment.dispute.lost` and `payment.dispute.won` set
`coin_purchases.dispute_id`, `dispute_status` (`open|lost|won`; a late `created` never reopens a decided dispute) and
`disputed_at`, shown in the admin payment detail and timeline. They are informational only: no coins, ledger rows,
host earnings or purchase status are changed automatically; admins decide any follow-up.

## Chat messages (pay-per-use)

There are no free messages. A boy's messages to a host are paid from his coin balance at that host's package price;
the host's messages to a boy are always free and unlimited. A package is `chat_message_limit` messages for
`chat_coins_per_package` coins of the host's current active plan.

- Opening a conversation (`POST /chat/conversations`) creates no message allowance.
- `POST /chat/conversations/{id}/messages` as a boy first uses messages left on the conversation's existing grants
  (older free `included` grants and packages already bought). When none is left it charges **one package of the host's
  current plan** automatically, in the same transaction as the message: coin debit (`chat_message_allowance`), a grant of
  `grant_type = extension` (so admin stats count it), and the host's share when she is a paid host
  (`chat_extension_earning`). Locks are taken in the order conversation, host, plan, wallet.
- The grant key is `auto-` plus the first 48 hex characters of `sha256(conversationId:senderId:messageIdempotencyKey)`.
  Retrying a message with the same `idempotency_key` and body returns the original message and never charges again.
- Refusals send nothing and charge nothing: no active plan `422` (`host_call_plan`); coin spending paused or wallet
  inactive `422`; balance below the package price `409 {"message":"You need 10 coins to send more messages to this host. Your balance is 4 coins."}`
  (clients refresh on 409).
- `POST /chat/conversations/{id}/extensions` still buys one package manually, only while no message is left; it is
  idempotent per `idempotency_key` and shares the charging code with the automatic path.
- A send that charged refreshes the boy's `wallet` and the host's `earnings` (`MemberPageUpdated`) after commit, besides the
  usual `chat` refresh.
- Conversation `messaging` for a boy: `remaining` is the unused messages on existing grants plus what his balance can still
  pay for (`floor(balance / coins) * chat_message_limit`, or 0 when the plan is inactive, spending is paused or the wallet
  is missing/inactive); `limit_reached` is `remaining === 0`; `extension` (`messages`, `coins`, `plan_name`,
  `wallet_balance`) is present when `remaining` is 0 and the plan is active, so the client can show how many coins are needed.
- `messaging.package` is `{ "messages": int, "coins": int }` for a boy whenever the host's plan is active (the same price
  `send()` charges), and `null` otherwise (including for a host viewer). Clients show it before the first send.
- `POST /chat/conversations/{id}/messages` accepts an optional `expected_package_coins` (integer, 1 to 1000000000): the
  package price the member saw. It is checked only when that send has to charge a new package; a mismatch returns
  `409` (`errors.chat.package_price_changed`) before any debit, so nothing is charged or sent. A send that uses a prepaid
  message, a retry of an already sent message, and a request without the field ignore it (old clients charge the current price).
- Manual purchase `idempotency_key` values starting with `auto-` are rejected with `422`: that prefix is reserved for the
  automatic charges made while sending.

## Calls (Agora RTC)

### `GET /calls/config`
```json
{"data":{"enabled":true,"app_id":"<agora app id>","ring_timeout_seconds":45,"heartbeat_interval_seconds":15}}
```

### Call payload (`CallPayload`)
```json
{"id":5,"type":"video","mode":"direct","status":"ringing","direction":"outgoing",
 "peer":{"id":9,"name":"Ananya","age":24,"photo":"https://.../profiles/9/photo","role":"girl"},
 "rate_coins_per_minute":40,"is_billable":true,"billed_minutes":0,"coins_charged":0,
 "created_at":"...","ring_expires_at":"...","answered_at":null,"answered_at_ms":null,"server_time_ms":1760000000000,"ended_at":null,
 "duration_seconds":0,"end_reason":null,
 "billing":{"balance":560,"funded_until":null,"seconds_remaining":null,"disconnect_at":null,"talk_seconds_remaining":null,"low_balance":false},
 "earnings":null}
```
- `answered_at_ms`: answer time as epoch milliseconds (server clock, millisecond precision), `null` until answered.
- `server_time_ms`: server clock in epoch milliseconds when the payload was built; clients use it with `answered_at_ms` to show the same call timer on both phones.
- `status`: `ringing|ongoing|ended|rejected|missed|cancelled|failed`.
- `peer.call_options` (`{"audio":bool,"video":bool}` or `null`) appears only on `GET /calls` and `GET /api/mobile/v1/calls` history rows (other payloads omit the key). It is an object only when the viewer is a boy and the peer is a girl, else `null`. Each type is true when her per-type switch is on, her account is eligible and not blocked in either direction, a paid host has an active plan, and she has accepted the current Host Terms. Presence and busy state are ignored on purpose (the app shows a call-again button even when she is offline; the real start still checks them). One block query and one terms query cover a whole page.
- `end_reason`: `hangup|insufficient_balance|connection_lost|timeout|rejected|cancelled|blocked|ineligible|null`
  (`ineligible` also when a participant's account is suspended or closed mid-call: the first API request of that
  member ends their ringing/ongoing calls after due minutes are settled).
- `billing` is present only for the paying caller; `earnings` (`{"paise":1200,"amount":"12.00"}`)
  only for the receiving paid host.
- `low_balance` is true when the caller's balance cannot fund one more minute beyond the minutes already paid
  (the next minute is prepaid shortly before it starts, so right after a prepay the balance is already net of it).
  `seconds_remaining` is the paid time left, counting down to `funded_until`; it may exceed 60 inside the
  prepay window (up to about 115 s at a 55 s lookahead). After `funded_until` the server ends the call unless the next minute was charged.
- `disconnect_at` / `talk_seconds_remaining` give the true remaining talk time: `funded_until` plus the whole
  further minutes the caller's current balance can fund (`floor(balance / rate)`; 0 extra while coin spending is
  paused). `talk_seconds_remaining` is rounded up like `seconds_remaining`. Both are null unless the call is
  `ongoing` with a `funded_until`, and are absent with `billing` for the callee and non-billable calls. They are
  recomputed on every read, so a top-up raises them on the next fetch. Display only: charging is unchanged.

### RTC payload (`RtcPayload`)
```json
{"app_id":"...","channel":"lvz_5_a1b2c3d4e5f6","uid":12,"token":"007...","expires_at":"..."}
```
`uid` is the member's user id. Token role: publisher, join + publish privileges.

Token lifetime (both the token and its privileges): free calls use `AGORA_TOKEN_TTL_SECONDS`. A billable call never
gets a token that outlives its paid horizon by more than a minute of grace:
`min(AGORA_TOKEN_TTL_SECONDS, max(60, funded_until + 60 s - now))` while ongoing, and
`min(AGORA_TOKEN_TTL_SECONDS, max(60, ring_expires_at + 60 s - now))` while ringing (caller). `expires_at` reflects it.
The `accept`/create tokens are therefore short (about two minutes); clients must call `POST /calls/{id}/token` when
Agora fires token-privilege-will-expire. That endpoint first settles every due minute (it can end the call with
`409 This call has ended.` when the caller cannot fund the next minute) and then issues a token for the new
`funded_until`.

### Endpoints
| Method | Path | Who | Result |
|---|---|---|---|
| POST | `/calls` | caller (boy) | body `{"type":"audio|video","callee_id"?:int,"profile_key"?:string,"random"?:bool,"idempotency_key":"uuid"}` → `201 {"data":{"call","rtc"}}`. `random:true` alone lets the server pick a host; `random:true` with the `profile_key` of a host from `GET /home/random-call-profiles` calls that host with `mode:"random"` (see Rules). `random:true` with `callee_id` is a `422`. |
| POST | `/calls/random-match` | caller (boy), app only | Random Call matchmaking. Creates no call and charges nothing for the match (like `POST /calls` it may settle the caller's own stale calls first); broadcasts no `member.page.updated`, no toast. Body `{"type":"audio|video","exclude"?:[profile_key...<=50],"match_token"?:string}`; keys are URL-safe base64 (`[A-Za-z0-9_-]`, max 512); `match_token` max 1024. A raw `profile_key` in the body is a `422`. **Pick mode** (no `match_token`): picks one host under the random-candidate rules, skipping the hosts in `exclude` (keys that do not decode are ignored; each response carries a fresh key for the same host, so exclusion is decided server-side). A free host is preferred over failing; paid hosts are skipped while the caller cannot afford one minute or coin spending is paused. **Confirm mode** (`match_token` from an earlier response): the token is encrypted and binds caller, host, call type and a 10-minute expiry; one that fails to decrypt, belongs to another caller, has another type or has expired is the generic `409 matched_host_unavailable`. Otherwise the host is re-validated with the `POST /calls` matched-host checks plus the spending-paused rule, and the same host is returned with an empty `orbit`, a fresh `match_token`, and `exclude` ignored. `200 {"data":{"match":{"profile_key","match_token","name","age","photo","presence":"online","is_paid_host","billable","coins_per_minute"},"orbit":[{"photo"}],"balance":int,"type":"audio|video"}}`; `photo` URLs are `GET /home/random-call-profiles/{key}/photo?mode=` links, `orbit` has up to 8 other eligible hosts (photo only), `coins_per_minute` is the rate `POST /calls` would charge (0 when not billable). Errors: `403` not a member or website session (`calls_app_only`); `422` validation (`exclude` over 50 keys) or `{"message","errors":{"coins":[...]},"required_coins":40,"balance":10}` when only hosts costing more than the balance remain; `503` calling or paid calling not configured; `409 {"message","code":"no_hosts_available","exhausted":bool}` (`exhausted:true` means eligible hosts exist but all are in `exclude`; the client may clear its exclusions and retry); `409 {"message","code":"matched_host_unavailable"}` (confirm mode: host no longer eligible, or the token is invalid, foreign, for another type or expired); `409 {"message","code":"spending_paused"}`; `409 You are already in a call.`. `throttle:30,1` (429). Also on `/api/mobile/v1`. |
| GET | `/calls/incoming` | callee | `{"data": CallPayload|null}` newest unexpired ringing call |
| GET | `/calls/{call}` | participant | `{"data":{"call"}}` |
| POST | `/calls/{call}/accept` | callee | charges minute 1, `{"data":{"call","rtc"}}` |
| POST | `/calls/{call}/reject` | callee | `{"data":{"call"}}` |
| POST | `/calls/{call}/cancel` | caller while ringing | `{"data":{"call"}}` |
| POST | `/calls/{call}/heartbeat` | participant | bills due minutes, may end call, `{"data":{"call"}}` |
| POST | `/calls/{call}/end` | participant | body `{"reason"?:"hangup|connection_lost"}` → `{"data":{"call"}}` |
| POST | `/calls/{call}/token` | participant of ringing/ongoing call | `{"data":{"rtc"}}` (reconnect/renew) |
| GET | `/calls?page=1` | participant | history, `{"data":[CallPayload],"meta":{...}}`; excludes calls the viewer has removed |
| DELETE | `/calls/{call}` | participant | remove a finished call from the viewer's own history → `200 {"data":{"id":5,"hidden":true}}`; idempotent; `409 {"message":"You can remove a call after it has ended."}` while ringing/ongoing; `404` for a non-participant |
| POST | `/calls/history/clear` | participant | body `{"up_to_id":int>=1}` (the highest call id the client has loaded) → `200 {"data":{"cleared_through_id":1230,"cleared":true},"toast":{...}}`. Raises the member's own watermark (table `call_history_clears`) to `min(up_to_id, own newest call id, oldest unfinished call id - 1)`; it never goes down, and no calls gives the existing watermark or 0. Calls with an id at or below it leave `GET /calls` for this member only; `GET /calls/{id}` still opens them. Ringing/ongoing calls always stay. Writes no `call_sessions` or money row; the other participant is unaffected. `throttle:5,1` (429), `422` on `up_to_id`. Realtime hint `member.page.updated` `["calls"]` to the caller only. Also on `/api/mobile/v1` |
| any | `/calls/gift-catalog` and the gift and gift-request routes | participants | see "In-call gifts" below |

Errors: `503` calling not configured; `422` `{"message":"Not enough coins...","errors":{"coins":[...]},"required_coins":40,"balance":10}`;
`409` callee busy/offline/type-disabled/without an active plan, no random host available, or the caller is already in a
call (`You are already in a call.`, also returned immediately by random calls); `409 {"message":"This member is no longer available. Shuffle again to find someone else."}`
when a random call names a `profile_key` whose host is no longer a valid random candidate (offline, call type disabled,
busy, blocked, ineligible, inactive plan or removed); `403` the caller is not allowed to call
(not a member / not eligible); `404 {"message":"This member is not available for calls."}` for a direct call whose
callee does not exist, is not a host, is unverified, underage, inactive or blocked in either direction. These cases are
deliberately indistinguishable so a raw `callee_id` cannot probe account facts; the specific 409 messages are only
shown for an otherwise eligible pair.

### In-call gifts
The caller (boy) can send a gift from the shared **gift catalog** to the host (girl) during an **ongoing, billable**
call, directly or by accepting the host's request for a specific gift. Gifts are priced in coins only; there is no custom
amount anywhere. The host earns her plan share of the gift's coins (the call's own `commission_percentage` and
`coin_value_micro_inr` snapshots, exactly as for minutes); the coins are debited and the share credited in one
transaction, then both participants get a realtime hint. Config: `config/call_gifts.php` (reserve, request TTL and
cooldown, per-call gift count). The catalog is managed in the admin "Gift management" module.

**Contract exception for `v1`:** the gift bodies changed from `coins` to `gift_id` without a version bump. Old app builds
receive `422` on send, request and accept (see "Legacy bodies"): released builds also send `coins` when accepting, so they must update to use gifts at all.

`GET /calls/gift-catalog` (auth, `throttle:api`, `Cache-Control: private, max-age=60`) lists the active gifts, ordered by
`display_order, id`. `image_url` is an absolute, versioned URL or `null` (no auth needed to fetch it):
```json
{"data":{"gifts":[{"id":1,"code":"rose","name":"Rose","coin_price":5,"image_url":null}],"reserve_coins":100}}
```

- The price is the catalog's `coin_price` at send time. `expected_coins` (optional, integer) is the price the app showed: if
  it differs from the current price the server answers `409 gift_price_changed` and charges nothing. The server never
  charges `expected_coins`.
- Accepting a request charges the request's snapshot (gift, name, image and coins frozen when the host asked, valid
  `request_ttl_seconds` = 60). Price edits or deactivation during that time do not change it.
- The caller must keep `reserve_coins` (100) after a gift. The server is the authority; `gift_options.max_sendable` is the
  app's hint. Due minutes are settled first, so the limits are judged on the balance after settlement (a settlement that
  ended the call is kept; the gift then gets `409`).
- One pending request per call. The same gift while one is pending returns that request; another gift is `409`. After a
  declined, expired or cancelled request the host waits `request_cooldown_seconds` (20):
  `429 {"message","retry_after_seconds":n}`. A request is accepted even when the caller cannot afford it, so the host never
  learns his balance.
- `idempotency_key` is per sender: replaying a key with the same gift (same request for an accept) returns the original gift
  without a second debit; reusing it for another gift/request is `422 {"errors":{"idempotency_key":[...]}}`. Accepting a
  request that is no longer pending with a new key is `409`. Accepting a request in its first second is `409`
  ("This request just arrived. Please try again."); the app retries after a moment.
- There are no daily coin caps. Only the per-call gift count (`gifts.per_call_max_count`, default 50, admin-editable), the 100-coin reserve and the spending pause limit a gift.

Endpoints:

| Method | Path | Body | Success |
|---|---|---|---|
| GET | `/calls/gift-catalog` | none | see above |
| POST | `/calls/{call}/gifts` | `{"gift_id":int,"idempotency_key":"16-64 [A-Za-z0-9_-]","expected_coins"?:int}` | `{"data":{"call":{...},"gift":{"id":91,"gift_id":1,"name":"Rose","image_url":null,"coins":5,"created_at":"..."}}}`; 20/min |
| POST | `/calls/{call}/gift-requests` | `{"gift_id":int}` | `{"data":{"call":{...},"gift_request":{"id":7,"gift_id":1,"name":"Rose","image_url":null,"coins":5,"status":"pending","expires_at":"...","mine":true}}}`; 10/min |
| POST | `/calls/{call}/gift-requests/{id}/accept` | `{"idempotency_key":"..."}` (`coins` prohibited) | `{"data":{"call","gift"}}`; 20/min |
| POST | `/calls/{call}/gift-requests/{id}/decline` | none | `{"data":{"call","gift_request"}}` unchanged, idempotent; 20/min |
| POST | `/calls/{call}/gift-requests/{id}/cancel` | none | `{"data":{"call","gift_request"}}` unchanged, idempotent; 20/min |

Legacy bodies: any `coins` key on send, request or accept is `422` (prohibited):
```json
{"message":"Gifts are now picked from the gift list. Please update LUVZY to send or ask for gifts.","errors":{"coins":["Gifts are now picked from the gift list. Please update LUVZY to send or ask for gifts."]}}
```
A missing or non-integer `gift_id` is `422` with `errors.gift_id`.

Errors: `403` wrong role (host sending, caller requesting); `404` non-participant, or a request of another call;
`409` call not ongoing/billable, request pending/closed/too new, spending paused; `503` calling disabled.
- `422` `gift_unknown`: `{"message":"This gift is no longer available.","errors":{"gift_id":[..]}}` for an unknown or inactive gift.
- `409` `gift_price_changed`: `{"message","code":"gift_price_changed","gift":{"id","name","image_url","coin_price"}}` (the current gift).
- `422` not enough coins (caller only): `{"message","errors":{"gift_id":[..]},"balance":400,"reserve_coins":100,"max_sendable":300}`.
- `422` `gift_call_limit_reached` (the call already carries the most gifts): `{"message","code":"gift_call_limit_reached","errors":{"gift_id":[..]},"limit":"call_cap","max_gifts":50,"gifts_sent":50}`.
- Every one of these four bodies also carries a machine-readable `"code"` (additive; message, `errors` and the other fields are unchanged): `gift_unknown` (422), `gift_price_changed` (409), `gift_not_enough_coins` (422) and `gift_call_limit_reached` (422). Apps match on `code` first; on `gift_unknown` and `gift_price_changed` they reload `GET /calls/gift-catalog`.

CallPayload additions (all `null` unless stated; viewer-specific):
```json
"gifts": {"coins_sent": 300, "latest": {"id":91,"gift_id":1,"name":"Rose","image_url":null,"coins":5,"from_request":false,"created_at":"..."}}   // caller, billable calls
"gifts": {"coins_received": 300, "earnings": {"paise": 1800, "amount": "18.00"}, "latest": {...}}   // callee, billable calls
"earnings": {"paise": 240, "amount": "2.40", "gift_paise": 1800, "total_paise": 2040, "total_amount": "20.40"}  // callee
"gift_options": {"can_send": true, "max_sendable": 300, "reserve_coins": 100, "limit": "balance", "call_gifts_remaining": 50, "call_gift_limit": 50}   // caller, ongoing billable
"gift_options": {"can_request": true, "cooldown_until": null, "call_gifts_remaining": 50, "call_gift_limit": 50}   // callee, ongoing billable
"gift_request": {"id": 7, "gift_id": 1, "name": "Rose", "image_url": null, "coins": 5, "expires_at": "...", "expires_in_seconds": 41, "mine": false}  // pending, unexpired
```
- `gifts.latest` is present only while gifts are open (ongoing billable call) and at least one gift was sent; it is the
  newest gift of the call.
- Caller `max_sendable = paused ? 0 : max(0, balance - reserve_coins)`;
  `can_send` is `not paused AND balance - reserve >= the cheapest active gift price AND call_gifts_remaining > 0` (false when the catalog is empty). `limit` is the reason sending is blocked or limited
  (`paused|call_cap|balance`); `call_cap` does not change `max_sendable`. Removed: `min_coins`, `packages`, `manual_max`, `max_coins`.
- Host `can_request` is false while cooling down, while one is pending, when the catalog is empty, or when no gifts are left on this call (`call_gifts_remaining` is 0).
- A row created before the catalog existed (no `gift_id`, no name) is shown as `name:"Coins gift"`, `image_url:null`.
- `cooldown_until` is the last declined/expired/cancelled request's time plus the cooldown while it is in the future
  (ISO 8601 with microseconds, as is `gift_request.expires_at`).
- `earnings.paise`/`amount` stay the minutes-only figures; `total_*` add gifts. Host earnings transaction rows of type
  `gift` add `gift:{"name","image_url"}`. Gift routes do not send the generic page-update hint: the service announces to
  both participants itself; clients refetch the catalog on that hint.

### Rules
- Calls are boy → girl. Both must be active, verified, 18+, not blocked either way; callee must have
  `audio_call_enabled`/`video_call_enabled` for the type and `presence_status=online`; neither side
  may be in another ringing/ongoing call.
- Random call with a `profile_key` (client-matched): the key must decode like a direct call's (otherwise the same generic
  `404 This member is not available for calls.`); the host must then pass exactly the random-candidate rules (active,
  verified, 18+ host with a photo, call type enabled, `presence_status=online`, not blocked either way, not in another
  ringing/ongoing call, active plan when paid) or the call is refused with the "no longer available" `409` above, and a
  billable host needs the caller's balance ≥ one minute (`422` with `required_coins`/`balance`, as for any call). The
  call is created with `mode:"random"`. A caller who is already in a call still gets `409 You are already in a call.`
  `random:true` without `profile_key` keeps the server-picked behaviour. Idempotency is unchanged: a replayed
  `idempotency_key` returns the original call (and never re-matches), and a key first used for a direct call cannot be
  reused for a random one (or the reverse).
- Removing a call from history (`DELETE /calls/{call}`) is per participant: it sets `caller_hidden_at` or
  `callee_hidden_at` for the viewer only. Only terminal calls (`ended|rejected|missed|cancelled|failed`) can be removed;
  a ringing call whose ring time has already run out is settled to `missed` first and can then be removed. The call row
  is never deleted: the other participant's history, billing, host earnings and the admin call pages are unaffected,
  and the remover can still open the call with `GET /calls/{call}`. Repeating the request returns the same `200`.
  Throttled at 20 requests per minute per member (own counter).
- Rate: paid host with an **active** plan (a paid host whose plan is missing or inactive is unavailable, and is
  never picked for random calls; free hosts are unaffected) → plan `audio_coins_per_minute`/`video_coins_per_minute`
  (snapshot at creation, with commission snapshot); otherwise the call is free (`is_billable=false`).
- Billable calls require balance ≥ one minute to start ringing and to accept.
- Prepaid per started minute, funded one lookahead ahead. Minute 1 is charged on accept. Minute n+1 is prepaid once
  `elapsed + lookahead > n x 60s` (heartbeat, token renewal, sweeper, or the queued settle job that runs at
  `funded_until - lookahead`), so a token renewal 30 s before expiry already gets a later expiry and the call is not
  dropped by Agora's TOKEN_EXPIRE. The lookahead is `CALL_BILLING_LOOKAHEAD_SECONDS` (config
  `agora.billing_lookahead`, default 40; empty or non-numeric means 40). It cannot be disabled and is always clamped
  to 35..55 s: below 35 s a call would drop at Agora's token renewal, 30 s before expiry. When a caller of an ongoing
  call receives coins (top-up, refund) or their coin spending is resumed, the server prepays right after that commit
  and announces `calls` to both participants, so the app refetches and renews the token.
- Strict boundary rule: minute n+1 has started only when `elapsed > n x 60s`; exactly 60.000000 s is still minute 1.
  Elapsed time is measured with microsecond precision (`answered_at`, `funded_until`, `ended_at` and the last-seen
  times are `timestamp(6)`). If the caller cannot pay a minute that has started, the call ends at `funded_until` with
  `insufficient_balance`. If only the prepay fails (too few coins), nothing extends and the call runs to
  `funded_until`, where the token and the job end it.
- Unstarted-minute refunds: every end of a billable call (hang-up, provider leave, `connection_lost`, ineligible)
  refunds each prepaid minute that had not started: the caller's coins, the host's earnings (or a receivable when the
  host already withdrew them) and a `call_minute_reversals` row, exactly once per minute. `/end` and provider leaves
  never prepay first. A started minute is refunded only by the short call rule below. A stale end (`connection_lost`) refunds only minutes that had
  not started when staleness was detected, so silencing heartbeats cannot reclaim minutes whose media was delivered;
  `ended_at` still shows the last sign of life.
- Short call refund: a paid call that ends within `CALL_GRACE_SECONDS` (default 10, inclusive, microsecond precision)
  of being answered gets minute 1 refunded, on any end path, when minute 1 is the only billed minute. The caller's coins
  are credited back and the host's minute-1 earning is reversed (or becomes a receivable if already withdrawn). The
  caller gets at most `CALL_GRACE_DAILY_LIMIT` (default 3) such refunds per Asia/Kolkata day, counted by posting time.
  Gifts are not refunded. Setting either variable to `0` disables the rule. The caller's wallet shows the refund as
  transaction type `refund` with the description "Refund: short call" (ledger type `call_grace_refund`). The host's
  reversal uses ledger type `call_grace_earning_recovery`. No migration is needed.
- Accepted risk: after a hang-up refund a modified client could keep media until its already-issued token expires
  (about 40-60 s at most). The Agora channel ban issued when the call ends stops it.
- Host earnings use the coin value snapshotted when the call was created; a call without a snapshot credits the host 0
  (it never falls back to the current setting).
- Every top-level call transaction is retried up to 3 times when MySQL aborts it as a deadlock victim, and the
  missed-call notification is written after the call row's transaction commits. The scheduled `calls:sweep` uses
  `withoutOverlapping(5)`.
- Ringing calls expire after `CALL_RING_TIMEOUT_SECONDS` → `missed` (callee gets an in-app notification).
- An ongoing call whose participant has not sent a heartbeat for `CALL_HEARTBEAT_STALE_SECONDS`
  ends with `connection_lost`. `php artisan calls:sweep` (scheduled every minute) applies timeouts,
  staleness and due billing; call endpoints also apply them opportunistically.
