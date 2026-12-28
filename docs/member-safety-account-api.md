# Member safety, account closure and system notifications — API contract

Status: implemented 2026-11-19. All routes are under `/api/v1`, require `auth:sanctum` (website: Sanctum session
cookie + `X-XSRF-TOKEN`; app: `Authorization: Bearer`) and return JSON. Validation errors use Laravel's
`{message, errors:{field:[...]}}` shape (422). The existing `AttachApiActionToast` middleware may add a `toast`
object to any response; clients must ignore keys they do not know.

## Blocking

### `GET /safety/blocked?page=1&per_page=20`
Members I blocked, newest block first. `per_page` is optional (1-50, default 20).
```json
{"data":[{"id":42,"name":"Asha","age":27,"photo":"https://api.example.com/api/v1/home/profiles/42/photo","scope":"all","blocked_at":"2026-11-19T06:30:00.000000Z"}],
 "meta":{"current_page":1,"last_page":1,"per_page":20,"total":1}}
```
`age` is `null` when no date of birth is stored. `photo` is `null` when the member has no profile image. The photo
route is the existing authenticated, eligibility-checked route, so it can answer 404 for a blocked member who is
no longer visible to you; show a placeholder.

By default only full blocks are listed (unchanged for existing clients); each item has `scope: "all"`. Add `?include=chat`
to also list messages-only blocks (`chat_block`, see "Chat contact info" below) with `scope: "chat"`; a member who has both
is listed once, as `all`.

### `POST /safety/blocked` — throttle 30 per minute
Blocks a member from their profile page, where there may be no conversation yet. Body `{"user_id": 42, "scope": "chat" | "all"}`
(both required, else 422). `200 {"blocked":"chat"|"all","user_id":42}`. Idempotent: repeating it is fine.
- `all` is the ordinary full block (`block` row): the profile answers 404 both ways and every existing block rule applies.
- `chat` creates a `chat_block` row: the profile stays visible, and sending or buying a message package is refused (403,
  neutral texts) in the conversation, whether it exists already or is opened later. See "Chat contact info" below.
Target rules are those of turning `block` on through `PUT /home/interactions/{target}`: 404 for yourself, an unknown or
inactive member, or a member who is not an eligible counterpart (same role, no usable city, under age, ...); 403 when
your own profile is not eligible to browse.

### `DELETE /safety/blocked/{user}`
Unblock. Idempotent: always `200 {"active":false}`, whether or not a block existed (it only ever removes the
caller's own `block` row for that member; follows and likes are untouched). Optional `?scope=chat` removes only the
caller's `chat_block` row instead (`scope` is `chat` or `all`, default `all`; anything else is 422).

### `PUT /home/interactions/{target}` (existing) — fix
Body `{type: like|interest|follow|block, active: bool}`. Turning an interaction **off** (`active:false`) is now
always allowed, even if the target was suspended or stopped being an eligible counterpart since (previously this
returned 404 and the member could not unblock/unfollow). Turning one **on** keeps the original rules (403 when the
caller's profile is incomplete, 404 for inactive/ineligible targets). Targeting yourself is still 404.

## Reporting a member

### `POST /safety/reports` — throttle 10 per hour per member (429 afterwards)
```json
{"user_id": 42, "category": "harassment", "details": "optional, max 1000 chars", "block": true, "block_scope": "chat", "conversation_id": 9, "message_ids": [101, 102]}
```
| Field | Rules |
|---|---|
| `user_id` | required, existing user, not yourself |
| `category` | required: `spam`, `harassment`, `impersonation`, `inappropriate_content`, `other` (the categories the admin Reports workflow stores/displays) |
| `details` | optional string, max 1000; HTML tags are stripped and the text is trimmed (stored in `user_reports.description`) |
| `block` | optional boolean; when true the member is also blocked (also applied when the report is a duplicate) |
| `block_scope` | optional `chat` or `all`, used only when `block` is true; default `all`. `all` is the ordinary member block, `chat` blocks messages only (`chat_block`) |
| `conversation_id` | optional (messages are optional with it); required with `message_ids`. The chat conversation must be between you and `user_id` (else 422 on `conversation_id`) |
| `message_ids` | optional array, max 20 distinct positive integers; needs `conversation_id`. Every message must belong to that conversation and have been sent by `user_id` (else 422 on `message_ids`) |

Creates a `user_reports` row: `status:"open"`, `priority:"normal"`, reporter = caller. The reporter must be an
`active` account (403 otherwise).

`201` new report / `200` an `open` or `under_review` report by the same reporter for the same member and category
already exists (it is returned unchanged; `details` of the repeat are ignored):
```json
{"data":{"id":17,"status":"open","created_at":"2026-11-19T06:30:00.000000Z"},"duplicate":false,"blocked":true,"block_scope":"chat"}
```
After the admin resolves or dismisses a report the member may report again.

`block_scope` in the response is `null` when `block` was not requested. A body snapshot and send time of each attached
message are stored in `user_report_messages` (the text stays even if the message is later removed). Repeating an open
report appends only messages not yet on it. Admins see them under "Reported messages" on the report page
(permission `reports.review`, no new permission) and as an "N messages" badge in the report list.

## Chat contact info (last seen and messages-only block)

### Last seen
`users.last_seen_at` (nullable timestamp) is refreshed by any authenticated member API request, at most once per 60
seconds per member, and when a member sets presence to offline (`PATCH /home/presence`). Conversation payloads
(`GET /chat/conversations`, `GET /chat/conversations/{id}`, open) add to `participant`:
`online` and `last_seen_at` (ISO 8601 or `null`). `online` is true when the member was seen within the last 5 minutes; a
host must also have her availability switch on and have accepted the current Host Terms (an offline host is not tracked, so
going offline hides her activity). Both are `false`/`null` when the conversation has no messages yet, and when a chat block
exists in either direction. Only the conversation counterpart sees them.

### Messaging state in the conversation payload
`messaging` adds `can_send` (bool), `blocked` (`null` | `by_me` | `by_them`) and `block_scope` (`null` | `chat`, my own
side only). `by_them` reveals nothing more: clients disable the composer and show "You can't send messages in this chat."
The conversation stays listed and readable for both members. Calls, discovery and stories are not affected.

### `POST /chat/conversations/{conversation}/block` — throttle 30 per minute
Body `{"scope": "chat" | "all"}` (required; participant only, else 403).
- `chat`: creates a `chat_block` row from me to them. `200 {"data": <conversation payload>}`.
- `all`: the existing full block (`block` row, same as `POST /safety/reports` with `block` or the interactions endpoint),
  so every current block rule applies and the conversation becomes unavailable (403) to both. `200 {"blocked":"all"}`.

### `DELETE /chat/conversations/{conversation}/block` — throttle 30 per minute
Removes only MY `chat_block` row (idempotent; participant only). `200 {"data": <conversation payload>}`, or
`200 {"blocked":"all"}` when a full block still hides the conversation. A full block is removed with
`DELETE /safety/blocked/{user}`.

### Sending while blocked
`POST /chat/conversations/{conversation}/messages` answers `403` when a `chat_block` exists in either direction, with
`message` `errors.chat.you_blocked_messages` ("You blocked messages from this member. Unblock to send a message.") when I
blocked, or `errors.chat.cannot_message` ("You can't send messages in this chat.") when they blocked me. A retry of a
message that was already stored still returns the original. `POST /chat/conversations/{id}/extensions` is refused the same
way (403, before any charge) and `messaging.extension` is `null` while blocked.

## Age check (18+)

Every sign-in and account payload carries `user.age_check`: `required` (no confirmed date of birth), `restricted`
(confirmed, under 18) or `null`. While it is not null, member routes answer 403 `date_of_birth_required` or
`age_restricted`. Still open: the endpoint below, support, account deletion, terms acceptance, block/unblock/report, the
member's own profile photo, host earnings/payout/withdrawals, `auth/me`, logout, and the routes that keep an ongoing call
alive or end it (`calls/{call}` GET, `heartbeat`, `token`, `end`).

`POST /profile/date-of-birth` `{"date_of_birth": "YYYY-MM-DD"}` (10 a minute): 200
`{"age_check": null, "date_of_birth": "YYYY-MM-DD"}`; 422 field errors for an invalid date, under 18 or 111 and over
(nothing is stored); 409 `date_of_birth_already_set` (change it in Edit profile).

## Account closure

### `POST /account/deletion` — throttle 5 per hour per member
```json
{"confirmation": "DELETE", "reason": "optional, max 500 chars"}
```
`confirmation` must be exactly `DELETE` (case-sensitive). The caller must be `active` (403 otherwise).

`200`:
```json
{"message":"Your account has been closed.","data":{"closed_at":"2026-11-19T06:30:00.000000Z"}}
```
`422` `{"message":"...","errors":{"account":["..."]}}` when the member has a ringing/ongoing call (expired rings are
settled first) or a withdrawal in progress (`pending`, `under_review`, `approved`, `processing`).

Effects (all in one transaction except session clean-up, which runs right after commit):
- `users.status` becomes `suspended`, the existing inactive status. **Nothing is hard-deleted**: profile, wallet,
  ledger, calls, withdrawals and reports are retained. A `user_status_histories` row is written
  (`active -> suspended`, no admin, reason `Member requested account deletion[: <reason>]`).
- All Sanctum tokens of the member are deleted; database session rows are deleted; the current web session is
  logged out, invalidated and its CSRF token regenerated. The client must drop its own credentials and show the
  signed-out state after a 200.
- Every sign-in path already requires `status = active`: website/app OTP verify no longer finds the account (the
  response is the normal `202 registration_required` handoff, but registering with that number fails with a 422 on
  `phone` because the number still belongs to the closed account), legacy email/password login returns 422, and a
  suspended account cannot link phones. Any administrator can restore the account from Admin > Users (status
  `active`), which is the recovery path for "I changed my mind" requests.

## System notifications (member inbox)

Rows are written to `user_notifications` with `campaign_run_id = NULL` through
`App\Services\Notifications\MemberNotificationService` and are read through the existing
`GET /notifications`, `PATCH /notifications/{id}/read`, `PATCH /notifications/read-all`. Each item now also has
`type` and `data` (both `null` for admin campaign messages):
```json
{"id":9,"title":"Coins added","message":"110 coins were added to your wallet.","type":"wallet.coins_added","data":{"purchase_id":3,"coins":110},"read_at":null,"created_at":"..."}
```
| `type` | Recipient | `data` | Notes |
|---|---|---|---|
| `story.approved` | story owner | `story_id` | only when an admin approved it; stories published instantly on upload are not announced |
| `story.rejected` | story owner | `story_id` | generic text; the admin's reason is never exposed |
| `story.reaction` | story owner | `story_id`, `actor_id` | not for removals, never for the owner's own reaction; at most one **unread** per (story, actor) |
| `story.comment` | story owner | `story_id`, `comment_id` | not when the owner comments |
| `story.reply` | author of the replied-to comment, and the story owner when different | `story_id`, `comment_id`, `reply_id` | never the replier |
| `withdrawal.approved` / `withdrawal.rejected` | host | `withdrawal_id` | once per withdrawal and outcome |
| `wallet.coins_added` | buyer | `purchase_id`, `coins` | once per purchase, written after the credit commits |
| `call.missed` | callee | `call_id`, `caller_id` | once per call |

No notification is written when either member has blocked the other (story activity) or when the actor is the
recipient.

### How `notifications_enabled` applies
`PATCH /notification-preferences` (`notifications_enabled`, default `false` at sign-up) is the member's opt-in for
**admin notification campaigns** only; campaign delivery still filters on it. System notifications above are the
member's own account inbox (calls, money, moderation outcomes, activity on their content) and are **always
stored** regardless of that flag, including missed calls. Clients should not hide the inbox when the flag is off.
