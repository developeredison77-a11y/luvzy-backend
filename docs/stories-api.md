# Stories — publishing, limits and admin moderation

Status: implemented 2026-11-20; admin approval workflow 2026-12-13. Member routes are under `/api/v1/home` (Sanctum, active members only).

## Publishing

Every member story upload (`POST /stories`) waits for an admin (2026-12-13, supersedes instant publishing):
`status = pending`, `approved_at = published_at = expires_at = null`. The response is `201` with
`moderation_status = "pending"` and the story payload (`status = pending`). `StorySubmitted` fires; no history row is
written until an admin decides. Boys and girls both post; viewers see only the opposite type.

A pending or rejected story is visible to its **owner only** (feed `mine`, `GET /stories/{id}`, its media); every other
member gets 404 (`StoryAccessService::isPublic` needs `approved` + `published_at` + a future `expires_at`). The
`media_review_required` setting never affects stories; it only governs member **profile photos**.

Admin approval (`StoryModerationService::transition`, permission `stories.approve`) is the only way a story goes live:
`status = approved`, `approved_by`, `approved_at = published_at = now`, `expires_at = now + expiration_days`
(**the countdown starts at approval, not upload**). Approval is refused with 422 on `status` when the media file is
missing, and approve/reject are allowed from `pending` only (a rejected story cannot be approved, an approved one cannot
be rejected). Rejection (`stories.reject`) needs a reason, keeps the media private and sends the owner the in-app
notice "Your story was not approved. Reason: ...".

Payload (`/api/v1` and `/api/mobile/v1`, additive): `approved_at` (ISO or null) and `rejection_reason` (the admin's
reason, **only for the owner and only while `status = rejected`**, otherwise null). The upload toast reads "Story
submitted. It goes live once approved."

Housekeeping (`website:prune-expired-stories`, hourly):
- Pending stories older than `STORIES_PENDING_MAX_AGE_DAYS` (config `stories.pending_max_age_days`, default 7, 0 = never)
  are rejected by the system: history actor none, reason "Not reviewed within N days", owner notified.
- Rejected stories are purged (row, media, history) `STORIES_REJECTED_RETENTION_DAYS` (config
  `stories.rejected_retention_days`, default 30, 0 = keep) after the rejection. The admin audit log row stays.
- Stories that were already live when instant publishing ended simply run to their own expiry (no backfill).

Daily cap: pending and rejected stories count against it; an owner who deletes a pending story frees the slot.
Realtime: an upload tells only the owner's own pages; the opposite audience is told when an admin approves it.
Admin: pending count badge on "Stories & Moderation" (`navigationCounts.pendingStories`, admins with `stories.approve` or
`stories.reject`), pending tab sorted oldest first.

Order of work in `POST /stories`: member/settings checks, **daily-cap pre-check (429, before any media work)**, media
inspection (ffprobe for videos), metadata stripping, then the owner-locked transaction that re-checks the cap and stores
the file. Stored file names are random with the extension of the stripped file (`jpg`, `png`, `webp`, `mp4`, `webm`).

### Safety net: automatic hide after reports

The automatic hide is a safety net for live stories and is backed by `App\Listeners\AutoHideReportedStory` (auto-discovered, listens to `StoryReported`).
When a story has reports from `STORIES_AUTO_HIDE_REPORT_THRESHOLD` **distinct, active** reporters (config
`stories.auto_hide_report_threshold`, default **3**, `0` disables; dismissed reports do not count) it is hidden:
`hidden_at = now`, `hidden_by = null` (null = the system), `hidden_reason = "Hidden automatically after reports from N
different members. An administrator should review it."`, plus a `story_status_histories` row
(`admin_user_id = null`, `from_status = approved`, `to_status = hidden`). It is idempotent, never un-hides, never deletes,
and fires **at most once per story**: if an administrator shows the story again, later reports do not re-hide it.
Admin list rows expose `hiddenBySystem` and `hiddenReason` (Hidden badge plus an "Auto-hidden" reason line); the story page
history shows the actor as "System (auto-hidden after reports)", a story approved before 2026-12-13 without an admin shows "System" as approver.
Admin hide and show both write a history row with the administrator as actor (`approved -> hidden`,
`hidden -> approved`) so the history shows the unhide. After an administrator has shown a story again it is never
auto-hidden again. `hiddenBySystem` in the admin payload comes from the latest hide history row (no administrator =
system), not from `hidden_by`.
Migration `2026_11_20_000002` adds `stories.hidden_reason` (also filled from the reason of a manual admin hide).

### Metadata stripping (EXIF/GPS)

Nothing is stored raw. Story images and member profile photos are re-encoded server-side after the EXIF orientation
is applied (Imagick when installed, GD otherwise; JPEG/PNG/WebP kept; the ICC profile is preserved with Imagick), which
drops EXIF/GPS, XMP, IPTC and text chunks. Story videos (mp4/webm) are remuxed with ffmpeg without re-encoding
(`-f <sniffed demuxer> -map 0:v:0 -map 0:a:0? -map_metadata -1 -map_chapters -1 -c copy`, local files only via
`-protocol_whitelist file`, 60 s timeout): only the first video and first audio stream survive (cover art and extra
tracks are dropped) and global/stream metadata, chapters and data tracks (e.g. the QuickTime location track) are removed.
The remuxed output is probed again with ffprobe and rejected (422) if it no longer plays or exceeds the maximum video
duration. If stripping fails (no image library, ffmpeg missing, corrupt file) the upload is rejected with **422**
(`errors.media` / `errors.profile_image`) and nothing is stored. `media_size_bytes` is the size after stripping.
ffmpeg is taken from `STORIES_FFMPEG_BINARY`, else next to `STORIES_FFPROBE_BINARY` (only when that path is absolute),
else `PATH`. GD decodes into memory, so before a GD decode the image's `width x height x 4 x 2` plus headroom is checked
against the remaining `memory_limit`; images that would not fit are rejected with **422** "This image is too large to
process. Try a smaller photo." instead of a fatal out-of-memory error (Imagick is preferred whenever installed).
Temporary files (`luvzy-media-*`) are removed on every path, at shutdown, and by the hourly
`website:prune-expired-stories` command when older than one hour. ffprobe validation
runs with `-protocol_whitelist file`, the demuxer pinned to the sniffed container and capped `-probesize` /
`-analyzeduration`.

Admin-uploaded member photos (Admin > Users > edit) go through the same stripper before they are stored.

**One-off for deployments:** photos stored before stripping existed (admin uploads, older member photos) can be cleaned
in place with

```
php artisan media:strip-profile-images --dry-run   # report only, writes nothing
php artisan media:strip-profile-images             # re-encode each file under user-profile-images/ in the same path
```

It re-encodes every `jpg/jpeg/png/webp` under `storage/app/private/user-profile-images/` (the `local` disk), keeps the
same path so database references stay valid, skips (and reports, exit code 1) any file that cannot be re-encoded and
leaves that original untouched. Safe to repeat; files that are already clean are left alone.

`201` response: `{"data":{...story payload, "status":"approved"},"moderation_status":"approved","video_duration_seconds":null}`.

## Comment and reply authors

Every comment and reply payload (`GET /stories/{story}/comments`, `GET .../comments/{comment}/replies`, and the `201`
and duplicate responses of the two POST routes) has `author: {id, name, photo}`. `photo` is the usual versioned
`MemberPhoto::url` (null without an approved photo); the photo route keeps its own access rules.

## Story viewers (owner only)

`GET /stories/{story}/viewers` (`/api/v1/home/...` and `/api/mobile/v1/home/...`, name `stories.viewers.index`, `throttle:api`)
lists who viewed the member's **own** story, newest view first (`viewed_at` desc, then row id desc), 20 per page, same
paginator wrapper as the comments list (`?page=N`):
```json
{"data":{"current_page":1,"per_page":20,"total":56,"last_page":3,"next_page_url":"...?page=2","prev_page_url":null,
 "from":1,"to":20,"first_page_url":"...","last_page_url":"...","path":"...","links":[...],
 "data":[{"id":311,"viewer":{"id":42,"name":"Aman","photo":"https://.../profiles/42/photo?v=ab12cd34ef56"},
          "viewed_at":"2026-12-24T09:30:00.000000Z","reaction":"❤️"}]}}
```
`reaction` is the emoji the viewer reacted with on this story, or `null`. `photo` is the usual `MemberPhoto::url`
(null without an approved photo; the photo route keeps its own access rules). Another member's story, an unknown id, a
soft-deleted story and a `removed` story answer **404** (same as `DELETE /stories/{id}`); guests get 401. The author's
own view, members blocked either way with the author, members whose account is not `active` (suspended, deactivated,
deleted) and members whose saved birth date is under 18 (a blank birth date stays) are left out of `data` and of `total`,
so `total` can be lower than the `view_count` in the story payload (which counts every view). An author whose own saved
birth date is under 18 gets 404, as on the comment routes. Pending and rejected stories answer 200 with an empty list.

## Upload limits

`GET /stories/settings` now also returns the limits a client can really upload within (the configured limit capped by
PHP `upload_max_filesize` and `post_max_size` minus 64 KB; `0`/`-1` in php.ini mean unlimited):
```json
{"enabled":true,"comments_enabled":true,"reactions_enabled":true,
 "max_image_bytes":10485760,"max_video_bytes":41943040,"max_video_seconds":60}
```
`POST /stories` validates against the same numbers, so the 422 names the real limit
(`{"message":"...","errors":{"media":["The file is too large. Images can be up to 10 MB and videos up to 40 MB."]}}` when PHP is configured to accept those sizes).
A file PHP itself rejected (`UPLOAD_ERR_INI_SIZE`) answers 422 with the same "too large" message instead of
"media is required". A request body above `post_max_size` is rejected by PHP before routing; for `api/*` it now
returns **413** with `{"message":"This file is too large to upload."}` (plus the usual `toast` key).
The app defaults to 10 MB images and 40 MB videos. PHP and any reverse proxy must allow the full request: set
`upload_max_filesize=40M`, `post_max_size=42M` (includes multipart headroom), and nginx `client_max_body_size 42m`.
Restart the PHP/web server after changing its configuration. Until then, the settings endpoint reports the smaller
effective limit and the website shows it before upload.

## Visibility rules

- **Hidden** (`stories.hidden_at` set by an admin): excluded from the feed and `/home`; `show`, `media`, `view`,
  `reaction`, `comments`, `replies` and `reports` answer 404 for other members. The owner still gets it from
  `GET /stories/mine` with `status: "hidden"` (and can open it with `show`/`media`) but cannot interact with it
  as if public (reaction/comments: 404). Hiding is reversible and does not touch media or expiry.
- **Soft-deleted** (`deleted_at` set by an admin, `deleted_by` = admin): 404 for everyone including the owner, absent
  from `mine`. The row, its history/reports and the media file are retained; the orphan-file sweep treats the file
  as referenced and **the hourly prune does not delete the media of soft-deleted stories, even after they would have
  expired** (audit/recovery copy). Stories removed by their owner or an admin "remove" action still lose their media.
  There is no restore endpoint yet (`restore()` is available on the model).
- Payload `status` values: `pending`, `approved`, `hidden`, `expired`, `rejected`, `removed`.
- Daily upload limit counts soft-deleted stories so deleting does not reset a member's quota.

## Admin

All routes are in the `stories.view` group; hide/show and delete additionally need `stories.remove`.

| Route | Body | Effect |
|---|---|---|
| `GET /admin/stories` | filters: `search`, `status`, `visibility=all\|visible\|hidden`, `deleted=without\|only`, optional `from`/`to`, `sort`, `direction`, `per_page` | Lists **all** stories (no default 14-day window). Without `from`/`to` the summary tiles are all-time (`analytics.summaryScope = "all"`) and only the chart shows the last 14 days. |
| `GET /admin/stories/{story}` and `/media` | — | Also work for soft-deleted stories. |
| `PATCH /admin/stories/{story}/visibility` | `{"hidden": true\|false, "reason"?: string<=1000}` | Hide/show; idempotent (repeating the state changes nothing and writes no audit row). Removed stories: 422. Audit `stories.hidden` / `stories.shown`. |
| `DELETE /admin/stories/{story}` | `{"reason": string 10-1000}` | Soft delete, sets `deleted_by`, keeps media. Audit `stories.deleted`. 404 if already deleted. |

Admin story/report pages resolve soft-deleted stories (`StoryReport::story()` and `StoryStatusHistory::story()` use `withTrashed()`).

## Favorites

`GET /home/favorites` lists every favorite the member saved that is still active, verified, an adult counterpart of the
right account type (online girls for boys; paid hosts need a call plan), and **not blocked in either direction** (the
previous listing rules). Each item additionally carries:

- `id`: the numeric user id **only when `GET /home/profiles/{id}` would answer 200 for this viewer**, otherwise `null`
  (viewer profile incomplete or under 18, target without a usable city, target without a known adult DOB, ...).
- `can_open`: boolean, `true` exactly when `id` is not null.

Clients should link to the profile only when `can_open` is true; `profile_key` is always present. Opening the profile
uses the same check, so every non-null `id` returns 200. Eligibility reuses the eager-loaded `hostCallPlan` relation
(no query per favorite).

## Blocking and profile access

`GET /home/profiles/{id}`, `GET /home/profiles/{id}/photo`, `GET /home/active-profiles/{profileKey}/photo` (and the
`active-girls` alias) and `GET /home/random-call-profiles/{profileKey}/photo` answer the usual 404 for a member
when either member has blocked the other (same `user_interactions` `block` rows the story feed uses). A member's own
photo is unaffected.

Block checks also apply to the member lists and to new interactions (same block rows, either direction):

- `GET /home` (`people`, `people_count`, `online_count`, `interested_people`, `interest_count`, `posts`),
  `GET /home/active-profiles` (+ `active-girls`), `GET /home/random-call-profiles`, `GET /home/favorites` and
  `GET /home/explore` never contain a member blocked by the viewer or who blocked the viewer.
- `PUT /home/active-profiles/{profileKey}/like`, `.../interest` and `PUT /home/interactions/{target}` with `active: true`
  and type `like`, `interest` or `follow` answer **404** across a block. Undoing (`active: false`) and the `block`
  type itself keep working.
- `GET /home` stories and the feed apply the same owner rule as `GET /stories/{id}`, including "a paid host needs a call
  plan".

## Stories turned off

When an admin turns stories off (`StorySetting.enabled = false`), `GET /home/stories` (after the usual access check) answers `404 {"message":"<errors.stories.unavailable>","code":"stories_disabled"}` on `/api/v1` and `/api/mobile/v1`; clients use the code to hide the strip and viewer. Status and message are unchanged, the `code` is additive. Saving story settings in admin broadcasts `member.page.updated` (`["stories","home"]`) to both member audiences immediately (not queued), after the save has committed.

## Generic 404 for the API

For `api/*`, `ModelNotFoundException` (route-model binding, `findOrFail`) and 404s without a message (including unknown
routes) answer `{"message":"Not found."}` (plus the usual `toast` key) instead of
`No query results for model [App\Models\User] 12`. Messages written on purpose are unchanged, e.g.
`"This member is not available for calls."`, `"Stories are currently unavailable."`.

## Admin dashboard and story list

- Dashboard `metrics.stories.active` = status `approved`/`active`, `expires_at` in the future, **not hidden**, not
  deleted; `expired` = published with `expires_at` in the past; soft-deleted stories only count in `createdInPeriod`.
- `GET /admin/stories`: the summary tiles come from one conditional-aggregate query, and `reportedStories` counts
  stories with reports within the same scope as the other tiles (follows `deleted` and the date range).
- Story rows and the detail payload expose `mediaAvailable`; the detail page shows "Media no longer available" when the
  file was pruned or removed, while `GET /admin/stories/{story}/media` keeps answering 404.

## Chat conversations search

`GET /api/v1/chat/conversations?search=&page=1`: `search` is optional and may be empty (`nullable`).
