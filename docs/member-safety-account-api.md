# Member safety, account closure and system notifications — API contract

Status: implemented 2026-11-19. All routes are under `/api/v1`, require `auth:sanctum` (website: Sanctum session
cookie + `X-XSRF-TOKEN`; app: `Authorization: Bearer`) and return JSON. Validation errors use Laravel's
`{message, errors:{field:[...]}}` shape (422). The existing `AttachApiActionToast` middleware may add a `toast`
object to any response; clients must ignore keys they do not know.

## Blocking

### `GET /safety/blocked?page=1&per_page=20`
Members I blocked, newest block first. `per_page` is optional (1-50, default 20).
```json
{"data":[{"id":42,"name":"Asha","age":27,"photo":"https://api.example.com/api/v1/home/profiles/42/photo","blocked_at":"2026-11-19T06:30:00.000000Z"}],
 "meta":{"current_page":1,"last_page":1,"per_page":20,"total":1}}
```
`age` is `null` when no date of birth is stored. `photo` is `null` when the member has no profile image. The photo
route is the existing authenticated, eligibility-checked route, so it can answer 404 for a blocked member who is
no longer visible to you; show a placeholder.

### `DELETE /safety/blocked/{user}`
Unblock. Idempotent: always `200 {"active":false}`, whether or not a block existed (it only ever removes the
caller's own `block` row for that member; follows and likes are untouched).

### `PUT /home/interactions/{target}` (existing) — fix
Body `{type: like|interest|follow|block, active: bool}`. Turning an interaction **off** (`active:false`) is now
always allowed, even if the target was suspended or stopped being an eligible counterpart since (previously this
returned 404 and the member could not unblock/unfollow). Turning one **on** keeps the original rules (403 when the
caller's profile is incomplete, 404 for inactive/ineligible targets). Targeting yourself is still 404.

## Reporting a member

### `POST /safety/reports` — throttle 10 per hour per member (429 afterwards)
```json
{"user_id": 42, "category": "harassment", "details": "optional, max 1000 chars", "block": true}
```
| Field | Rules |
|---|---|
| `user_id` | required, existing user, not yourself |
| `category` | required: `spam`, `harassment`, `impersonation`, `inappropriate_content`, `other` (the categories the admin Reports workflow stores/displays) |
| `details` | optional string, max 1000; HTML tags are stripped and the text is trimmed (stored in `user_reports.description`) |
| `block` | optional boolean; when true the member is also blocked (also applied when the report is a duplicate) |

Creates a `user_reports` row: `status:"open"`, `priority:"normal"`, reporter = caller. The reporter must be an
`active` account (403 otherwise).

`201` new report / `200` an `open` or `under_review` report by the same reporter for the same member and category
already exists (it is returned unchanged; `details` of the repeat are ignored):
```json
{"data":{"id":17,"status":"open","created_at":"2026-11-19T06:30:00.000000Z"},"duplicate":false,"blocked":true}
```
After the admin resolves or dismisses a report the member may report again.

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
