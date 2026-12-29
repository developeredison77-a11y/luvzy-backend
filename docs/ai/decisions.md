## 2026-12-29 — Update type decides the app update behaviour

- **Owner decision:** the update type alone decides what an older app gets. Supersedes "versions below the minimum are always blocked" (2026-12-26).
- **Update version:** `android_latest_version`, or `android_min_version` when no latest version is saved.
- **Off** (`android_update_enabled = false`): nothing, in either type (unchanged).
- **Optional:** apps below the update version see Update now / Later and keep working. Nobody is blocked and the server never answers 426. Later postpones that version for the app process. The public payload sends `latest_version` = the update version and `minimum_version` = null, so older app builds, which still block below `minimum_version`, read it the same way.
- **Mandatory:** apps below the update version get the blocking update screen (no Later; Back does not leave) and 426 on the app API. The payload keeps both saved versions.
- **Admin page:** a live "what members see" line. Version, type, link and message are greyed out while updates are off; their saved values are kept.
- **No migration:** the existing `android_update_enabled` and `android_update_mode` columns are used. The payload cache key moved to `app-settings:public:v2`, so no pre-change payload is served after a deploy.

## 2026-12-26 — App update ON/OFF toggle

- **Owner decision:** the App version section has an ON/OFF switch (`app_settings.android_update_enabled`, default on). Off = no version checking and no update prompts: `/app-status` returns `android.update.enabled: false` with `latest_version` and `minimum_version` null (so old app builds that ignore `enabled` also show nothing), and the version gate (`effectiveMinimum`) returns no floor, so no 426. Maintenance and migration are not affected. Saved versions are kept while off.
- **Payload:** `android.update` = `{enabled, latest_version, minimum_version, mode, store_url, message}`.
- **Auto-fill:** the admin page gets `suggestedLatestVersion` = highest valid x.y.z `push_devices.app_version` reported by at least max(3, 5% of all members with a versioned device) distinct members on devices seen in the last 30 days (cached 5 minutes; the 5% share stops a few colluding accounts planting a version in a big fleet), with `suggestedLatestVersionMembers` shown in an amber "not saved yet" hint. It pre-fills Latest version only when none is saved; it is saved only when the admin presses Save.
- **Update types:** mandatory = blocking update screen (every version below latest); optional = Update now / Skip (Skip postpones that version for the app process); versions below the minimum are always blocked.

## 2026-12-24 — App Settings module

- **Owner decision:** an admin "App Settings" page (permissions `app_settings.view` / `app_settings.manage`, Super Admin only) with four sections: app version, app migration, maintenance, website Play Store banner. Each save needs a reason, a recent MFA check, is rate limited (10/min) and audited as `app_settings.<section>_updated`.
- **Public contract:** `GET /api/v1/app-status` and `GET /api/mobile/v1/app-status` (no auth, `throttle:60,1`, `Cache-Control: public, max-age=15`). Open apps and the website re-read it on the realtime `member.page.updated` event with resource `app_status` (immediate, to the boy and girl audiences). The payload is cached forever under `app-settings:public:v1` and forgotten after the save commits.
- **Version gate (app surface `/api/mobile/v1/*` only):** `X-App-Version` carries the versionName `x.y.z`, compared with `version_compare`. A missing or unparsable header is allowed (old installs). Effective minimum = latest version when the update mode is `mandatory` and a latest version is set, else the minimum version. Below it: 426 `{message, code: app_update_required, update}`. Rules: versions `^\d{1,4}\.\d{1,4}\.\d{1,4}$`, minimum <= latest.
- **Maintenance:** one shared message (title, description, restore message) for the app and the website, plain text. App maintenance blocks the app surface (503 `app_maintenance`). Website maintenance blocks `/api/v1/*` (503 `website_maintenance`), sign-in and registration included. Maintenance wins over the version gate.
- **Never blocked:** app-status, logout, broadcasting auth, webhooks (Razorpay, Agora NCS, APITxT), the signed push decline link and the admin panel. Website also keeps legal documents and signed-out account deletion with its OTP endpoints. Any member in a ringing or ongoing call (caller or callee) keeps every call route (heartbeat, end, leave, gifts, billing), but starting a call and accepting one are refused while a gate is on. The call table is read only when a gate is on.
- **Migration:** client-only. The server blocks nothing for it. The package id must equal the `id` of its Play Store link.
- **URLs:** `https://play.google.com/store/apps/details?id=<package>`, host exactly `play.google.com`, path exactly `/store/apps/details`, package id `^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$`. Copy fields are required when their section is switched on.
- **Not changed:** `php artisan down` is not used. Old app builds on `/api/v1` count as the website surface (website maintenance affects them; they have no version gate).
- **Deploy:** run `php artisan migrate --force` (creates `app_settings` and the two permissions, granted to Super Admin).

## 2026-12-24 — Auto-offline after any 3 missed calls

- **Owner decision:** "If a host fails to answer 3 consecutive audio/video call attempts, automatically change their status to Offline. Also, send both an in-app notification and a push notification informing the host that they have been automatically marked as offline because they missed 3 consecutive calls." Follow-ups: count any 3 consecutive unanswered calls, even from the same caller. The push respects the host's "offline alerts" setting.
- **Supersedes SEC-M-01's per-caller count** (2026-12-19, "each caller counts once per streak"). Now every ring-out of a call to an online host counts, the same caller included. Staging showed why: one tester calling 3 times counted once, so the host stayed online.
- **Rules kept:** only ring-outs (no answer within `agora.ring_timeout`, 45 s) count. A decline and a caller cancel are neutral (they neither count nor reset). Answering a call resets the run. Going online (herself or by an admin) resets it. The legacy policy-denied guard (`wasActiveDuringRing`) stays. The switch to offline happens in the same transaction as the call's move to missed. Threshold is `agora.host_auto_offline_after_missed` (default 3, 0 disables).
- **Columns:** `users.missed_call_streak` is the run length. `users.missed_call_streak_callers` is now only an audit list of the run's callers (duplicates allowed). Nothing else reads it. No migration.
- **Notification (exactly one per auto-offline):** automatic template `host_auto_offline` (category host, transactional, admin-editable), inbox type `call.auto_offline`, title "You're offline", message "You missed 3 calls in a row, so we set you offline. Go online when you're ready to take calls." (`{calls}` is "1 call" or "N calls"), link `/home`. It is always written to her inbox, unless she turned off all notifications (her global switch, unchanged behaviour). The push goes only when `profile.offline_alerts_enabled` is on, the admin automatic-notification policy allows the type, and FCM is configured, and it carries the same title and message. With her switch off the row is stored and the push is recorded as skipped (`offline_alerts_off`). If the policy refuses the automatic path, the same text is written straight to the inbox. The 10-minute offline-alert dedupe does not apply.
- **No duplicate:** `SendHostOfflineAlert` no longer reacts to the `missed_calls` presence source, so the generic `host_offline_alert` is only sent for admin changes.
- **After the switch:** her other ringing calls end, boys' lists drop her, and a new call to her is refused with 409 "This host is offline right now." She goes back online herself.
- **Deploy:** no migration. Run `php artisan db:seed --class=NotificationTemplateSeeder --force` once so the new template row exists (non-overwriting, it never touches edited templates). Without the row the type still works with the catalog text, but admins cannot edit it. Then `php artisan queue:restart`.

## 2026-12-24 — Short paid call refund (10 s, 3 per day)

- **Owner decision:** "go with 10 s / 3 per day - don't affect or break the security and code standard".
- **Rule:** a billable call that ends within `agora.call_grace_seconds` (default 10) of being answered is refunded. Only minute 1 is refunded, and only when no later minute was billed. The caller gets the coins back. The host's minute-1 earning is reversed. Ledger type `call_grace_refund` shows to the member as "Refund: short call" (wallet type `refund`).
- **End moment:** `billedThrough ?? endedAt` in `CallBillingService::finish()`. For provider leaves, `reconcileProviderLeave()` uses the end of the reported second (`leftAt->endOfSecond()`), because Agora reports whole seconds.
- **Boundary:** inclusive. Exactly 10.000000 s is refunded. 10.000001 s is not.
- **Cap:** at most `agora.call_grace_daily_limit` (default 3) refunds per caller per day. The day is Asia/Kolkata, counted by posting time. The count is a locking read taken under the caller's user row lock and coin wallet lock. The fourth short call keeps its minute 1.
- **Reused keys:** the refund uses `call:{id}:minute:1:reversal`. The host recovery uses `call:{id}:minute:1:earning:reversal`, and only when money is recovered now. The new ledger types are `call_grace_refund` and `call_grace_earning_recovery`.
- **Invariant:** only the grace rule reverses minute 1. Unstarted-minute refunds start at minute 2 or later. A `call_minute_reversals` row with `minute = 1` therefore always means a grace refund.
- **After a refund:** the call row is zeroed. `billed_minutes = 0`, `coins_charged = 0`, `host_earnings_paise = 0`, `funded_until` is left as is, so the reported talk time stays real. A replay or a late leave then does nothing.
- **Late leave:** a delayed Agora leave on an already ended call still pulls `ended_at` back and reverses unstarted minutes, but refunds minute 1 only if the call first ended within `agora.call_grace_seconds` + 10 s of the answer. A long call cannot be refunded by an early leave notice that arrives late.
- **Gifts:** never refunded.
- **Ratings (owner decision, 2026-12-24):** "block ratings for all refunded calls. Only successfully completed, non-refunded calls should be eligible for ratings." `CallRatingService::isRateable` refuses an answered paid call with no billed minute (accept charges minute 1, so that means refunded): `can_rate` is false and rate or skip returns 409. A short call that kept its minute (daily limit used up) and free calls stay rateable. A late Agora leave never refunds a call the caller already rated (a skip does not count): that call keeps minute 1, so a refunded call never carries a rating. Rating and the late leave both lock the call row.
- **Agora channel ban (owner decision, 2026-12-24):** keep it on in production. It needs `AGORA_CUSTOMER_ID` and `AGORA_CUSTOMER_SECRET`, which `AgoraTokenService::paidReady()` already requires, so paid calls cannot run with the ban off. If the ban request fails, both apps can keep media until the RTC token expires; the host earns nothing for minute 1 of a refunded call (gift earnings are kept).
- **Host already withdrew:** the amount becomes a receivable, the same as an unstarted-minute refund today.
- **Admin alert:** rule `host_short_paid_calls_24h` (`config/fraud.php`). It flags a host with at least 10 answered billable calls of 10 seconds or less in 24 hours. It is a review signal only. It never blocks a host or a call.
- **Config:** `CALL_GRACE_SECONDS` (clamped 0..30, empty or non-numeric means 10) and `CALL_GRACE_DAILY_LIMIT` (empty or non-numeric means 3). Set either to `0` to disable the refund.
- **Migration:** none. No new table or column.
- **Abuse bound:** a caller can get at most 3 free short calls per day. Each one costs the host minute-1 earning. The admin alert shows hosts that get many short paid calls.

## 2026-12-20 — Ring-device readiness fields are client-asserted

- **Fields:** `notifications_permission`, `incoming_call_channel` and `full_screen_intent` on `push_devices` come from the app and are not verified by the server.
- **Accepted risk:** a girl who fakes them only harms her own availability, and it corrects itself. The first call push to a dead registration returns FCM `Unregistered`, `SendCallPush` deletes the row, and `RingDevicePresence::reconcile` sets her offline. `MissedCallPresenceGuard` (three unanswered calls) is the backstop.
- **Out of scope:** proving a real device needs Play Integrity.
- **Fid takeover:** registering an FCM id that another account holds can set the previous owner offline (reconcile runs for her too). It requires knowing her FCM token, which is never exposed, and is correct for a shared phone.

## 2026-12-17 — Admin Chat Monitoring: read-only search, stats and permissions

- **Read-only:** `ChatMonitoringService` only SELECTs. It never calls `ChatMessagingService` and never writes read/delivered state, conversation timestamps, events, notifications or jobs. No moderation action on chats.
- **Permissions:** `conversations.view` gives metadata. `conversations.evidence.view` plus recent MFA (10 min) gives previews, messages, search and report snapshots. `reports.review` gives report lists, reported flags and block direction. `reports.identities.view` is documented but not seeded, so reporter and reported ids are hidden from everyone until granted.
- **Search:** `LIKE` scoped to one conversation. Each request scans at most the newest 2000 messages and returns a `nextBeforeId` for paging. FULLTEXT was rejected: it adds write overhead on every send and has ngram/token limits for Indian-language text. Search `from`/`to` use IST day bounds.
- **List:** cursor pagination (20 per page) ordered by `updated_at`, `id`. Name search caps at 50 matches. A forged cursor opens page one. List `from`/`to` use the app timezone.
- **Stats:** integers only, cached 300 s under `admin:chat-monitoring:stats:v1:{IST date}`. "Messages today" finds the first message id since IST midnight with a primary-key binary search, then counts from that id.
- **Audit:** `conversations.viewed` on every detail view. Message views and searches are deduplicated for 10 minutes per admin and conversation, and record no text or search terms.
- **Performance:** measured on MySQL with 20k conversations and 300k messages, every list, filter and search query ran under 100 ms with no full scans on `chat_conversations`, `chat_messages` or `user_interactions`. Not measured: the name search (`users.name LIKE '%x%'` scans `users`, as the Users admin page already does) and per-conversation message counts on very long conversations (each page counts each conversation's messages through the `(conversation_id, id)` index).

## 2026-12-13 — No location at sign-up; the city starts as Kochi (supersedes the 2026-12-07 city suggestion)

- **Decision (owner):** registration never reads the device or browser location. The website and the app show an editable City field that starts as "Kochi"; the member can change it. A blank or missing city is still saved as `UserProfile::DEFAULT_CITY` ("Kochi").
- **Removed:** `POST /api/v1/website/location/city` and `POST /api/mobile/v1/location/city` (`LocationController`, `ResolveCityRequest`, `NearestCityResolver`, `config/location.php`, throttle `location-resolve`), the website `geolocation.ts` and `customerApi.resolveCity`, the app `ApproximateLocationChannel`, `SuggestCity` and its fakes, and Android `ACCESS_COARSE_LOCATION`.
- **Privacy:** the privacy policy now says LUVZY does not access or collect device location. Play Console Data safety: remove "Approximate location".

## 2026-12-12 — Notification management: 40 templates, 6 automatic, delivery tracking and push

Supersedes the 2026-11-10 "Notification draft boundary" (drafts only, no send) and the 2026-11-12 "in-app delivery only" rules in both notification campaign entries. Push is now used for the six automatic types and for campaigns.

- **Templates:** 40 default templates, seeded by `NotificationTemplateSeeder` (`App\Services\Notifications\NotificationTemplateCatalog`). Keys are unique; an existing row, including a soft-deleted one, is never overwritten, so admin edits survive re-seeding. Split: 6 automatic (transactional) and 34 campaign-only. "Call Request" (#13) is the automatic `incoming_call`; there is no separate Incoming Call template.
- **Automatic types (only these 6 fire from backend events):** `new_message`, `incoming_call`, `missed_call`, `purchase_success`, `withdrawal_update`, `account_verification`. The other 34 templates are sent only by an admin campaign (manual or scheduled). Nothing triggers them from activity, presence or marketing jobs.
- **Existing activity rows outside the 6 stay in-app only.** Online alerts, likes, interests, matches, story notices, host plan, photo review, report outcome, rating, Spotlight and support rows keep writing inbox rows. They are never pushed and are not tied to templates (decision Q2).
- **Hierarchy (`AutomaticNotificationPolicy::decide`, evaluated in this order):**
  1. Global master off: denied (`master_off`). Absolute.
  2. Template soft-deleted or disabled: denied (`type_off`). Absolute. A template row that was never seeded counts as enabled for everyone, with fallback text.
  3. Per-user override (`user_notification_overrides`; global switches in `notification_automatic_settings`): when present, it decides. It can lift a boys/girls "off", but it never bypasses steps 1 or 2.
  4. Boys/girls: allowed only when the global boys/girls flag AND the template's boys/girls flag are both on (`audience_off`). Other account types are allowed.
  5. Member's own `notifications_enabled` off: denied (`user_opted_out`). Applies to inbox rows and to every type except the incoming-call push (below).
- **Master switch is its own column.** Turning it off and on again restores each per-type and per-audience flag exactly; nothing rewrites those flags.
- **Incoming call is essential (2026-12-20, supersedes the earlier gating; `CallSessionPushObserver`):**
  - `AutomaticNotificationKeys::ESSENTIAL = [incoming_call]`. `AutomaticNotificationPolicy::decide()`/`decideBulk()` always allow it, whatever the master, type, audience, per-member override and member opt-out say. The push-only delivery row is still recorded.
  - Admin shows it as `essential` and refuses to change it (`updateType` and `setOverride` return 422, nothing written). Other automatic types are unchanged.
  - Never gated: the `call.cancel` push, call creation and accept, billing, and the in-app ring (Reverb and polling). An incoming call writes no inbox row.
  - `MissedCallPresenceGuard` keeps its policy-denied handling only for rows written before this change; no new denials are produced.
  - **Reachability:** `CalleeReachability` does not read the incoming-call policy; the push is never policy-denied now, so it has nothing to read.
- **Push text is generic.** New message: "New message" / "You have a new message" (no sender name, no message body). Missed call, purchase and withdrawal pushes name no amount, order id, payment id or sender. Verification names the status only. Push data carries only ids, title, body, optional https image and an allowlisted deep link.
- **Delivery statuses** (`notification_deliveries`): `queued`, `sending`, `accepted`, `failed`, `skipped`, plus engagement `opened` and `clicked` (set once each, via `POST /api/v1/notifications/{id}/engagement`). `accepted` means FCM answered 2xx. **`delivered` is never written or displayed.** Skip reasons include the policy reasons above, `no_device` and `fcm_disabled`.
- **Queues:** `push` (incoming-call and cancel pushes, `SendCallPush`), `default` (automatic notification pushes), `push-bulk` (campaigns). Two supervised workers (2026-12-20): a dedicated `--queue=push --timeout=30 --tries=1 --sleep=1` so a long bulk job never delays a ring, and `--queue=default,push-bulk --timeout=80 --tries=5`.
- **Campaigns:** `transactional` purpose is allowed only for System-category templates (the request validator refuses it otherwise), because transactional bypasses the offers switch. Campaigns do not call the automatic policy. They use `CampaignDeliveryGuard`: active status, `notifications_enabled`, `promotional_notifications_enabled` for promotional sends, audience filters, quiet hours in `Asia/Kolkata` (`NOTIFICATIONS_QUIET_HOURS_TIMEZONE`; schedules stay UTC), at most 3 promotional sends per user per 24 h, a 12 h same-template dedupe window, and expiry.
- **Promotional opt-out is separate.** `promotional_notifications_enabled` blocks promotional campaigns only. It never disables transactional pushes or inbox rows. `notifications_enabled` gates all in-app notifications.
- **Retention:** `user_notifications` kept 15 days; `notification_deliveries` kept 90 days (`notifications:prune`, daily 03:40, `--days=15`, `--delivery-days=90`).
- **Stale sweep:** `notifications:sweep-stale-pushes` runs every 10 minutes. A push still `queued` or `sending` after 60 minutes is marked `failed` with `fcm_error = stale`. A lost campaign push is re-dispatched once before that.

# 2026-12-10 — Calls only ring a girl who is reachable now; manual gift maximum; admin call ratings

## Offline call restriction (server-side presence)

- **Problem:** `CallService` checked only the stored `presence_status`. A girl who toggled online and then logged out, lost her session or was inactive for days stayed callable, so a boy could ring a dead phone (ghost call plus a push that nobody could answer). An FCM token existing proves nothing about presence.
- **Rule (one predicate, `App\Services\Calls\CalleeReachability`):** a girl is reachable when ALL hold:
  1. `users.presence_status = 'online'` (her own switch; a token or push device alone never counts),
  2. `users.status = 'active'` and `users.is_verified = 1` (suspended and unverified accounts are refused as before; Host Terms, call-type switches, plan, blocks and busy state keep their own checks),
  3. a live session: a non-expired Sanctum token (`expires_at` in the future and younger than `sanctum.expiration`, 30 days), or a web session row in the `sessions` table. When `session.driver` is not `database` a web login cannot be verified, so that half is not required,
  4. recent server-observed activity: `users.last_seen_at` within `agora.callee_fresh_window_minutes` (default 15, foreground), OR a push device registered on a live token with activity (`users.last_seen_at` or `push_devices.last_seen_at`) within `agora.callee_push_window_hours` (default 24, backgrounded app that FCM can wake).
- **Why these numbers:** `last_seen_at` is touched by every member API request, at most once a minute, and not at all while a girl is offline. A foreground app therefore keeps it under a minute old, and 15 minutes absorbs a short network gap or a paused tab. A backgrounded or closed app stops calling the API, but FCM can wake it, so she must stay callable for as long as her install is plausibly alive: 24 hours is a deliberate limit, far shorter than the 30-day token life, so a phone that nobody has opened for a day or more is not rung. Both windows are configurable (`CALL_CALLEE_FRESH_WINDOW_MINUTES`, `CALL_CALLEE_PUSH_WINDOW_HOURS`).
- **Where it applies:** direct and random call creation (`pairProblem`, `randomCandidateQuery`) answering the existing 409 "This host is offline right now."; call accept (a ringing call whose host stopped being reachable is failed with `end_reason = ineligible`, no billing, 409); the Explore/Online listings, counts and Home "online" flags (`HomeController`), the Spotlight card flag and the realtime presence patch (`PresencePayload`). Who is listed is unchanged except that an unreachable girl shows as offline and is left out of "online only".
- **Going offline while it rings:** `CallService::endRingingCallsFor()` fails every ringing call of the host (status `failed`, `end_reason = ineligible`, nothing billed). The existing `call.cancel` push (CallSession observer) then clears her devices and both open apps are told. It runs when she switches offline (member presence endpoint), when an admin sets her offline, after the missed-call guard sets her offline, and on logout when no live session is left. Forced logout, suspension and unverification already ended calls through `MemberSessionTerminator`. The status is `failed` (not `missed`) so the missed-call guard never counts it; the app maps `ineligible` to "not connected" (`_endReason` in `active_call_bloc.dart`), so no new end reason is needed.
- **Stale pushes:** `SendCallPush` already drops an `incoming` push when the call is not ringing or its ring expired, and the push ttl equals the remaining ring seconds, so a stale push cannot ring a phone after the call closed.
- **Known limit:** a girl who only uses the website without a mobile install and keeps a tab open without any request for more than 15 minutes is treated as away until her next request. Admin-created web sessions share the `sessions` table; a collision with an admin id can only keep a web-only girl's session check true.

## Gift maximum (send and request)

- **Decision (owner, 2026-12-11, replaces the 2026-12-10 "manual max 50, packages exempt" rule):** one maximum caps EVERY gift amount, typed or package, for a boy's send, a girl's request and the accept of a request: `gifts.manual_max_coins`, admin-editable, default 1000 (`call_gifts.manual_max_coins`). The minimum stays 50. The reserve (the boy keeps 100), daily caps and request cooldown are unchanged.
- **Packages:** no exemption any more. `GiftAmountPolicy::packages()` lists only the configured packages (100, 300, 500) at or under the maximum, so an admin who lowers the maximum below a package hides it in the apps and the server refuses it. Request creation, direct send and request accept all use `allows()`; an old request above today's maximum is refused at accept with a 422 that names `manual_max`, and can still be accepted with a smaller `coins`.
- **Validation:** the three gift requests only accept a JSON integer (string, float, null, array refused with 422), 1 to 1,000,000; the service then applies the minimum, maximum, reserve and caps (422).
- **Setting:** stored as a revision of `gifts.manual_max_coins` (category `call_gifts`) in the coin-revenue settings store, edited on Admin > Gifts with `gifts.settings.manage`, a reason, recent MFA, an audit row (`gifts.caps_updated`) and a revision only when the value changes. Allowed range: the minimum gift up to 10,000.
- **API:** `gift_options.manual_max` (caller and host) is the overall maximum; `gift_options.packages` is filtered by it; the host's `max_coins` equals the maximum.

## Admin call ratings

- Read-only: the call list has a Rating column and filter (`rating` = rated, 1-5, skipped, unrated) and a ratings summary; the call detail shows stars, comment, skipped, rater and rated host; a girl's user detail shows count, average, skipped, star distribution and the latest ratings (skips are never averaged). All under the existing `calls.view` / `users.view` permissions. No moderation (hide or delete) action exists for ratings, so none was added.

# 2026-12-07 — Website sign-up suggests the nearest city; every member has a city (supersedes the 2026-11-21 removal of location)

- **Problem:** a website member who registered without a city was invisible to girls (`HomeController::hasUsableCity`) and blocked from Spotlight (`SpotlightBookingService`, `Website/SpotlightController`), and the website never detected a location.
- **Decision (owner):** sign-up shows an editable City field that starts as "Kochi". If the browser shares a position, the nearest city replaces it unless the member already edited the field. Without a position (denied, timeout, no API) or farther than 200 km from every listed city (including outside India), the city stays "Kochi". The register API accepts an optional `city`; a blank or missing city is saved as `UserProfile::DEFAULT_CITY` ("Kochi") on both the website and the app path.
- **Privacy / cost:** no paid or third-party service is used. `POST /api/v1/website/location/city` (`api.website.location.city`, throttle `location-resolve`, 20/min per IP) finds the nearest entry of the offline list in `config/location.php` (about 250 Indian cities, haversine, `nearest_city_max_km` = 200). The coordinates are used once for that lookup: never stored, logged or sent anywhere. The `signup_latitude/longitude/location_accuracy_m` columns stay null (`WebsiteOtpAuthTest` asserts it). The privacy policy says the same.
- **Backfill:** migration `2026_12_07_000002_default_blank_member_city_to_kochi` sets "Kochi" on boy and girl profiles whose city is blank (checked in PHP, Unicode-aware). Rows of other account types are untouched. `down()` is a no-op. No backup was taken (owner: no backup needed for luvzy_db operations).
- **Admin:** `UserProfileUpdateService` refuses a blank city (422 on `city`) when the resulting account type is boy or girl.
- **Tests:** `NearestCityResolverTest`, `LocationResolveApiTest`, `DefaultMemberCityTest`, `WebsiteOtpAuthTest`.

# 2026-11-25 — Configured locales work before translation publication

- **Decision:** expose each configured locale in public language/version APIs and accept it in registration, request locale resolution and account preferences. Inactive or unpublished locales receive the English message bundle while keeping their locale code, direction and plural rules. Bundle responses mark English fallback. Drafts remain private; unknown codes remain unavailable.
- **Rationale:** all 23 configured locales must be selectable without claiming unpublished text is translated. Deactivation must not leak a previously published translation.
- **Data:** additive migration inserts only missing reference language rows and preserves existing/admin-managed rows. It was applied only to the local development database; production data was not changed.
- **Recorded by:** Codex, following the user's request to fix locale 404s across all languages.

## Coin Economy & Revenue Management — 2026-11-16

- The repository has no real Razorpay, Agora, Reverb, purchase/refund, call/chat billing, commission ledger, or payout transfer source. Do not fabricate actual revenue or expenses from generic wallet adjustments.
- Coin value is a versioned planning estimate only. Store setting revisions append-only and do not revalue existing balances/purchases. Use a distinct server calculation service with integer minor units and return money values as decimal integer strings to avoid JavaScript precision loss.
- Payment gateway fees remain labeled planning assumptions. Agora costs are not seeded; administrators must enter invoice/contract unit prices and exchange data before an estimate can include Agora cost.
- Require an explicit inclusive/exclusive customer sale-tax basis. If tax, gateway or Agora inputs are missing, withhold eligible net/commission estimates.
- Plan commission is read from the host plan; the configurable default commission is retained for policy/future plan defaults. Shared operating expenses never reduce host commission.
- Keep actual revenue, provider reconciliation, usage billing, earnings, settlements and profit marked unavailable until real idempotent source events are integrated.

## 2026-11-17 — Boy registration verification and always-online presence

- Both shared customer registration paths set `is_verified=true` for boys; retain that policy and initialize their `presence_status` to `online`.
- Treat boy profiles as online in Home listings/counts/payloads even when existing stored presence is stale. Force online on member presence updates and reject admin attempts to set boys offline. Keep girl presence behavior unchanged.
- **Approved by:** User request.
- **Recorded by:** Codex.

# 2026-11-13 — Terms page belongs to the public website

- **Area:** `/terms` public page.
- **Decision:** Remove the Laravel Terms route, Blade view and CSS; serve the screenshot-based public page from `luvzy-website`.
- **Rationale:** User explicitly requested the page in the website and asked to remove it from the admin/backend project.
- **Approved by:** user request.
- **Recorded by:** Codex.

# 2026-11-20 — Favorites-only profile discovery query

- Apply favorites inside the eligible profile query using correlated `EXISTS` predicates, preserving current gender-specific like/interest behavior without materializing all target IDs in PHP.
- Skip collecting all matching profiles for Explore City/Interest facet values when `favorites_only=1`; Likes and Matches only use server-side text search and pagination.
- Approved by: user request for optimized Likes/Favorites and Matches results.

# 2026-11-20 — Remove city eligibility from Explore directories

- Do not require a city for Explore, Favorites, Likes, or counterpart profile reads/photos. Keep city available as optional search text, not as a visibility gate.
- Reuse the existing adult-consent policy for boy profiles whose DOB is unspecified; known minors and unverified targets remain excluded.
- Avoid loading the unpaginated eligible-profile set for City/Interest facets because these website filters were removed.
- Approved by: user correction to remove city checks from Explore.

# 2026-11-20 — Laravel Reverb transport and page invalidations

- Install Laravel Reverb with `php artisan install:broadcasting`; keep REST for initial/private page data and use queued, resource-only events as refresh hints.
- Use private per-user channels plus the opposite account-type audience for eligible discovery changes. Never broadcast private page records.
- Keep `REVERB_APP_SECRET` backend-only. The website receives only the public Reverb key and connection coordinates.
- Current unresolved evidence: browser socket opens, but private channel auth returns 401 despite `/api/v1/auth/me` returning 200. Channel feature tests pass; do not mark live private delivery complete until this difference is resolved.

# Decisions

## 2026-11-17 — Profile photo owner access

- Allow an active authenticated user to retrieve their own approved profile image even when their discovery profile is incomplete.
- Keep discoverability, verification, and opposite-profile eligibility checks for requests to view another user's image.
- **Recorded by:** Codex.

## 2026-11-17 — User-directed host pricing migration guard removal

- Remove the `HOST_PLAN_PRICING_DROP_APPROVED` manual environment gate from the legacy pricing drop migration at the user's explicit request.
- Retain migration data-integrity checks for unassigned paid hosts, plan assignments on ordinary accounts, and paid-host profile eligibility.
- Keep the separate Cities removal gate intact; it protects a different destructive schema change and was not included in the request.
- **Approved by:** User request.
- **Recorded by:** Codex.

## 2026-11-16 — Admin UI interaction-state scope

- Keep the Luvzy admin design system and page-specific button variants. Add only scoped cursor and visible-focus behavior to the admin shell, auth pages, and portaled admin dialogs; do not rewrite page button classes or alter event/API contracts without a confirmed defect.
- The local app has no authorized admin test session. Browser QA can verify unauthenticated admin login/recovery and responsive layout, but protected page interactions must be reported as unverified rather than tested with real credentials or financial data.

## 2026-11-16 — User-level interaction rates migration (ordinary-profile policy pending)

- Reuse `host_call_plans`, `users.host_call_plan_id`, host selection snapshots, and existing admin/API architecture; do not create a second plan store.
- Preserve old columns through an audit and assignment phase. Do not infer a 20-message chat package from a legacy per-minute chat amount. Hosts that cannot be explicitly mapped remain unassigned; the final drop migration must guard against unassigned paid hosts and is not run automatically here.
- Treat existing plan-selection rows as historical selection snapshots. This checkout has no persisted call/chat billing transactions, sessions, package allowances, or payout ledger to migrate.
- Implementation assumption pending user confirmation: ordinary non-paid-host profiles use standard interactions with no paid rate; do not assign host plans to ordinary accounts.

## 2026-11-16 — Featured female profile selection

- **Superseded by user direction:** Persist selection on the users table as `is_featured`, default `false`; clear the flag for all users before enabling it on the selected girl.
- Search only active accounts whose profile `account_type` is `girl`; return profile image URLs through the existing admin-protected image route.
- Require `users.view`, `users.profile.view`, and `users.update` to discover/select/save; record selection changes in the admin audit log.
- Rationale: make selected state directly available on user records while preserving one global featured profile.
- The earlier singleton-table implementation was superseded before the migration was applied.

## 2026-11-16 — Active Girls capability response

- Include each profile's existing video/audio/chat enable flags and corresponding per-minute rates in the authenticated Active Girls response.
- Keep target eligibility and opaque profile keys; require the viewer to be active and authenticated, without requiring a complete discovery profile to browse Active Girls. The website uses the capability/rate values to conditionally render informational options.
- **Approved by:** User request.
- **Recorded by:** Codex.

## 2026-11-16 — Per-user communication availability

- **Area:** Admin user editing and video-call candidate eligibility.
- **Decision:** Add `video_call_enabled`, `audio_call_enabled`, and `chat_enabled` boolean columns with default `true`, preserving existing availability. Admin updates include all three values in the existing audited user update. Random Call listing and private video photo access require `video_call_enabled`.
- **Rationale:** Independent switches let admins control each communication mode; default-on avoids changing existing users' behavior during rollout.
- **Approved by:** User request for enable/disable toggles on `/admin/users/{user}/edit`.
- **Recorded by:** Codex.

## 2026-11-16 — Separate rates by communication mode

- **Area:** User coin rates, admin user editor, Random Call API.
- **Decision:** Rename the existing database rate to `coins_per_minute_video` to preserve its current values; add unsigned `coins_per_minute_audio` (default 50) and `coins_per_minute_chat` (default 10). Require all three rates in the existing admin update flow and record each in the existing audit change set. Rename Random Call response keys to video-specific names and update its website consumer.
- **Rationale:** Video continues to use the previously configured amount while audio and chat become independently editable and safely defaulted.
- **Approved by:** User request to split rates and expose them on the admin user edit page.
- **Recorded by:** Codex.

## 2026-11-15 — Admin users manual ordering

- **Area:** Admin user list, database ordering, and account creation.
- **Decision:** Add indexed unsigned `users.order_number`. Migration backfills the existing newest-first order; the users list uses this order by default. Reorder requests move one user relative to another under row locks, rebalance positions, and record an audit event. Drag controls are available only in the unfiltered default-order list, with up/down buttons for keyboard and touch. Newly created users receive their auto-increment ID as `order_number`; after migration and every reorder, existing positions are contiguous from 1 through the user count, so the new ID sorts last.
- **Rationale:** Preserve the current initial list, persist manual changes across pages, prevent filtered/sorted subsets from changing global order ambiguously, and append new accounts without a racy max-plus-one query.
- **Approved by:** User request.
- **Recorded by:** Codex.

## 2026-11-15 — Home profile detail authorization

- **Area:** Profile detail opened from a backend Home listing.
- **Decision:** Home profile cards use authenticated `GET /api/v1/home/profiles/{user}`; return only eligible counterpart profile fields and interaction state. The detail page persists interest via the existing interaction endpoint. Missing or denied profiles render unavailable without fixture fallback.
- **Rationale:** Keep Home dynamic through profile navigation and reauthorize each target at read time.
- **Approved by:** User request; follow-up resolves independent judge finding.
- **Recorded by:** Codex.

## 2026-11-13 — Admin Cities state selection

- Keep the existing `/admin/cities` routes, `cities.manage` authorization, audit trail, schema and registration APIs.
- Use one server-owned config list for India’s states/UTs. The admin form selects a state/UT; the backend derives its canonical name and two-character code from the selected code, so clients cannot save a mismatched pair.
- Approved by: user request. Recorded by: Codex.

## 2026-11-13 — Local demo OTP routing by account availability (SUPERSEDED by OTP-first registration handoff)

- **Area:** Shared OTP service plus App/Website request contracts.
- **Decision:** Historical behavior: local/testing requests for unlinked numbers returned `registration_required` before OTP verification. Superseded: all valid numbers receive OTP; verified unlinked numbers receive a one-time registration token. Production request responses remain generic; stored but unverified phones become verified after successful OTP.
- **Rationale:** Make demo sign-in useful without creating auth challenges that can never sign in, while retaining production anti-enumeration and phone-possession proof.
- **Approved by:** User request for existing-account home routing and new-number registration routing.
- **Recorded by:** Codex.

## 2026-11-13 — Accurate OTP eligibility guidance

- **Area:** Website and App OTP request response messages.
- **Decision:** In local/testing, explain that `123456` is usable for phone sign-in only when the number is already linked, or during authenticated phone linking after account credentials are accepted. Keep production responses generic and retain placeholder challenges and eligibility checks.
- **Rationale:** The previous demo message implied every request had a verifiable challenge, but unknown/ineligible numbers intentionally receive a placeholder to prevent enumeration.
- **Approved by:** User report of immediate OTP rejection.
- **Recorded by:** Codex.

## 2026-11-13 — Help page ownership

- Keep the customer Help page in the React website, not this Laravel backend. Remove its backend route, Blade view and page-specific stylesheet. Backend Terms links use in-page sections instead of a removed route.

## 2026-11-12 — Public LUVZY Help page

- Expose `/help` through a public `Route::view` outside the admin auth group. Link Help and Connect navigation to this page so reading support content requires no login.
- Keep support contact as an explicit placeholder because no verified customer support address is configured in this checkout. Do not imply the support workflow is live.
- Reuse the public Terms design tokens and logo; provide accessible native disclosure controls for FAQ answers.

## 2026-11-12 — Public Terms of Service page

- Add a standalone Blade page at `/terms` with a dedicated public stylesheet. Match the supplied dark violet responsive design without pulling in the admin shell.
- Keep the supplied page’s “Legal draft · not for publication” warning. Mark unresolved operator, payment, jurisdiction, earnings and contact details with explicit placeholders; do not imply those terms have been verified.
- Reuse the existing transparent LUVZY logo asset and use links to existing/section destinations where customer signup and support routes are not present in this checkout.

## 2026-11-12 — Notification campaign delivery

> SUPERSEDED in part 2026-12-12 (see that entry): the in-app-only delivery rule no longer holds. Push now runs for automatic types and campaigns.

- User authorized customer account and inbox integration for both Flutter and website. Use in-app delivery only (no push provider existed then; FCM was added on 2026-12-10 for incoming calls only — see that entry). Audiences are all active opted-in users, opted-in `boy`/`girl` profiles, or one searched opted-in user. Schedule immediately, once, daily until cancelled, or daily through a selected UTC range.
- Use Sanctum stateful HttpOnly sessions and CSRF for the website; 30-day revocable Sanctum bearer tokens in Flutter secure storage. Historical decision superseded by phone OTP sign-in and OTP-first registration; email/password remains only for existing-account phone linking and legacy auth endpoints. Registration requires adult consent and defaults in-app notification consent to off. Preserve other prototype workflows as local.

## 2026-11-12 — Consistent field-level validation UX

- Disable native browser constraint popups on admin forms and remove HTML `required` attributes. Keep Laravel request validation authoritative and render errors next to their fields with a shared invalid-control style.

## 2026-11-12 — Withdrawal approval without payout details

- Bank details remain visible and retriable when available, but their absence or fetch failure does not block the internal approve decision. Approval changes review status only; it does not initiate or settle a payout, so actual transfer requirements remain separate.
- The independent judge and security review confirmed the existing approval/review permission checks, reason validation, pending-only locked transition, and audit/history behavior remain enforced.

## 2026-11-12 — Shared admin flash presentation

- Render success and error flash messages through one reusable toast component at the bottom-right. Keep field-level validation errors next to their fields.
- Auto-dismiss success after five seconds and errors after eight seconds; support manual dismissal and responsive safe-area spacing without adding a dependency.

## 2026-11-12 — Coin package display reordering

- Keep `display_order` as the catalog's canonical sequence. A drag/drop or keyboard move places one package before/after another, then atomically resequences the catalog and writes an audit event. Reordering is restricted by the existing `coin_packages.manage` permission and adds no schema or dependency.
- Default new packages to available for future purchases. Detail pages are read-only and use the shared admin detail layout; package editing remains in the existing configuration dialog.

## 2026-11-10 — Initial architecture constraints

- Keep the existing Laravel 12 application and database. Use only additive migrations; never reset or recreate data.
- Keep the Zaria checkout read-only. Reuse ideas such as request allowlists, thin controllers, Inertia layouts, and server pagination only after adapting them to LUVZY requirements.
- Treat the website and v23 prototypes as fictional client-side demonstrations, not evidence of deployed backend behavior or financial contracts.
- Keep admin authentication and authorization server-enforced. Build configurable roles and permissions; do not seed a production password or public default admin.
- Private chats and media require a separate least-privilege evidence capability and access audit; general admin pages show metadata only.
- Prototype ₹500 withdrawal minimum, 18+ withdrawal rule, package examples, conversion ratios, and role restrictions remain demonstration behavior until product/finance owners approve them.
- Do not implement or represent payment execution, calls, push delivery, or email delivery as integrated until providers and contracts exist.
- Existing backend path has no Git metadata. Do not create a repository or alter `.gitignore` without instruction.

## 2026-11-10 — Administrator role assignment boundary

- Role assignment applies to existing admin accounts; account creation remains an interactive operator CLI action to avoid password delivery policy assumptions.
- A manager cannot change their own role or grant permissions they do not hold. Only a Super Admin may assign the Super Admin role. At least one other active Super Admin must remain before a Super Admin can be downgraded.
- Role-permission catalog editing remains unavailable until role governance and MFA/recovery policy are approved.

## Pending business decisions

- For admin forms, use `noValidate` and targeted inline errors instead of native browser validation bubbles. Keep Laravel validation authoritative; mark the affected visible control with `aria-invalid` and associate visible feedback accessibly. Do not remove server-side requirements.

- Production auth identity and login factor; admin MFA provider and recovery policy.
- Final admin roles, permission grants, role assignment authority, and break-glass process.
- User account types/statuses and profile moderation/visibility policy.
- Coin precision, INR tax/rounding, purchase/refund/reconciliation rules, revenue recognition, platform commission, and earnings conversion.
- Withdrawal threshold, eligibility, KYC, payout provider, review separation, holds, retry/reversal, and appeal policy.
- Chat evidence access purposes, approvers, retention, and permitted evidence types.
- Story/media retention, removal/restoration rules, report categories, severity, and appeals.
- Notification providers, consent, delivery evidence, campaign approval, and retention.
- Data retention/deletion rules, timezone for reporting, and active-user event definition.


## 2026-11-10 — Story moderation boundary

- Add story metadata and status-history tables as an additive schema. Do not store or serve private media or content until storage authorization and evidence access policy exist.
- Moderators may remove active stories with a mandatory reason and audit record. Restoration remains disabled until policy permits it. Expiration is derived from `expires_at`; media engagement metrics remain unavailable until persisted events are integrated.
- Deletion of users/stories remains restricted by foreign keys pending retention and privacy deletion rules.

## 2026-11-10 — Report evidence and identity access

- User report identity and evidence are omitted from standard GET responses. Access is a separate permission-gated POST operation that requires a case-specific purpose and writes an audit event before returning the requested field in a one-request flash.
- Story report records retain report metadata and reasoned status history only. Evidence and private media are not stored or served because an approved evidence retention/storage policy is absent.
- User identity and report evidence use separate permissions. Audit-list views omit purpose text and sensitive values; a purpose is not a substitute for an approved retention and review policy.

## 2026-11-10 — Profile analytics semantics

- Show stored-field coverage counts and shares for the currently filtered user cohort. Do not label the result “profile completion” or infer required fields until product approves a versioned checklist.
- Aggregate counts only; do not expose field values through the analytics payload. Coverage includes profile row, account type, date of birth, city, occupation, and non-blank bio.

## 2026-11-10 — Dashboard aggregate authorization

- Executive dashboard operational aggregates are returned only when the administrator holds the matching module permission: `reports.review`, `stories.moderate`, `wallets.view`, or `withdrawals.review`.
- Distinguish current moderation backlog from report submissions in the selected period. Story state uses stored status and expiry timestamp. Wallet balances stay grouped by asset/unit; ledger values are entry counts, not cross-asset sums. Pending withdrawal sums remain integer minor units and are not labeled as payouts.

## 2026-11-10 — Notification draft boundary

> SUPERSEDED 2026-12-12: campaigns and automatic notifications can now be sent (see that entry). The drafts-only boundary no longer holds.

- Store only in-app title/message drafts, reflecting the prototype's notification surface. No recipient, schedule, campaign, delivery, or engagement state is represented.
- A draft cannot be sent or scheduled from the admin. Only the Super Admin role receives `notifications.templates.manage` initially; the permission remains configurable through role management.
- Create/update requires an operational reason and audit record. Audit before/after values retain title, content length, and a SHA-256 content fingerprint while excluding message text.
- Provider, consent, audience rules, and campaign approval remain pending; no delivery claim or synthetic template is seeded.

## 2026-11-12 — Notification campaigns require delivery and recurrence decisions

> SUPERSEDED in part 2026-12-12: the "in-app inbox only" channel rule is replaced by in-app plus push (see that entry).

- User delegated channel choice and explicitly approved both clients. Use an in-app inbox only (no push provider existed then; FCM now covers incoming calls only — see 2026-12-10), application timezone UTC, and immediate, one-time, and daily date-range campaign modes.
- Add Sanctum auth/inbox API as required for client delivery. Website uses stateful HttpOnly session cookies; Flutter uses revocable bearer tokens in secure device storage. Keep unrelated prototype workflows local. Revalidate target users at delivery and allow recipients to disable in-app notification preference.

## 2026-11-10 — Story reporting and sort semantics

- Story date filters, list/detail timestamps, and creation analytics disclose and use the configured application timezone (currently UTC); date-only chart buckets are formatted without applying the browser timezone.
- Status sorting uses the same active/expired/removed state derived from status plus expires_at that the table displays. Ties use story ID for stable pagination.
- MySQL sessions use `DB_TIMEZONE` with a UTC default so timestamp grouping and the disclosed app timezone agree. Deployment must keep this setting aligned with `APP_TIMEZONE`; the existing `.env` was not changed.
# Admin demo data seeder (2026-11-11)

- Add an explicitly invoked demo seeder that creates 51 synthetic records per persisted admin listing module. Restrict it to `local` and `testing` application environments and do not invoke it from the default `DatabaseSeeder`, which prevents accidental production seeding.
- Use stable `demo.*` identities and create-only idempotent operations so reruns do not overwrite records an operator has already changed while testing workflows.
- Seed users, profiles, user reports, stories, story reports, coin packages, wallet accounts with matching immutable ledger entries, pending withdrawal requests, notification drafts, and audit rows. Do not seed admin credentials, role/permission changes, payout execution, or media/evidence.

# Violet admin visual direction (2026-11-11)

- Apply the supplied dashboard/table references to the shared admin shell: grouped navigation, dark plum sidebar, rounded pale workspace, generous white panels, and compact violet active states.
- Keep LUVZY's violet as the product accent and retain semantic status colors. Do not add visual-only global search, notification, or column controls without working backend behavior.
- Add dashboard queue/finance KPIs only when the existing permission-scoped metrics are present. No API or authorization behavior changes.
- Give the report/attention panel a 1.75:1 desktop share over the story panel to preserve label and metric readability at the target desktop width. Add top-bar page search over the same permission-filtered navigation only; Enter opens the first result and ⌘K/Ctrl+K focuses the field.

# Admin table styling (2026-11-11)

- Style admin tables through shared CSS so list modules share the reference's tinted header, readable labels, taller rows, and subtle violet hover states.
- Render existing detail/review links as labeled eye icons and existing edit buttons as labeled pencil icons. Do not add inactive ellipsis controls when no additional action exists.

# Admin table pagination (2026-11-11)

- Use a shared pagination footer across all paginated admin tables: result range, page-size selector (10, 25, 50, 100), page indicator, and first/previous/next/last controls.
- Default every admin list and wallet ledger to 10 rows. Keep page-size query values allow-listed and preserve active filters while changing page or page size.


# Sample earnings chart (2026-11-11)

- User explicitly requested a dummy dashboard chart for audio calls, video calls, and chat. Generate deterministic client-side sample coin-unit series based on the selected date range.
- Label the chart, totals, and tooltip as sample values; do not imply they represent persisted earnings or real call/chat accounting. No backend schema, endpoint, or rate policy is introduced.

# Admin date picker styling (2026-11-11)

- Style all existing admin native date inputs from shared CSS so filters, dashboard range controls, and package scheduling fields stay visually consistent without replacing native date input accessibility or behavior.

# Admin calendar popover (2026-11-11)

- Native date input popup styling is controlled by the operating system and cannot match the requested violet design. Use a shared React calendar popover rendered in a portal, with outside-click/Escape dismissal, month navigation, range constraints, clear/today actions, and fixed positioning so admin panels do not clip it. Keep the trigger styling consistent across all admin date fields.


## 2026-11-11 — Advanced dashboard analytics source-of-truth boundary

- Reuse the existing authenticated Inertia `/admin/dashboard` route and permission-aware dashboard service. Do not create parallel analytics endpoints unless the existing response becomes inadequate.
- Report only persisted source records. Wallet credits/debits and balances remain exact coin/unit ledger facts; they are not purchases, revenue, creator earnings, or call/chat consumption without source mappings and accounting rules. Withdrawal requests/review states are not payouts.
- Payment, recognized revenue, refunds/chargebacks, settlement, call/chat billing, presence/activity, and profit remain explicitly unavailable because there are no corresponding persisted event tables or approved revenue rules. Do not add orphan event tables without operational writers and idempotency contracts.
- Reporting range defaults to a rolling last 30 calendar days; timestamps are stored/queried in UTC and bucketed in the selected reporting timezone. Keep point-in-time balances/backlogs separate from period totals.
- SUPERSEDES the 2026-11-11 sample earnings chart decision for the advanced BI dashboard: sample financial values are removed from the production dashboard.


## 2026-11-11 — Wallet ledger analytics index

- Add an additive index on `wallet_ledger_entries.created_at`: dashboard and wallet-period queries filter the immutable ledger by timestamp without constraining the leading `wallet_account_id` of the existing composite index. No historical data is updated.

## 2026-11-11 — Advanced dashboard sample mode

- User explicitly requests dummy data now for the admin dashboard and will wire live analytics later. This supersedes the earlier production-only dashboard display for the current prototype slice, but all sample financial and user metrics must carry a persistent, prominent demo-only label.
- Reuse existing `AdminDemoDataSeeder` for persisted sample admin records; do not store fabricated payment, call, creator-earning, revenue, or payout entries in financial ledgers. Provide deterministic static analytics values for the missing event sources.
- Simplify dashboard controls to custom start/end date only. Preserve filter values in the query string and apply them to date-series and selected-period sample summaries.

## 2026-11-11 — Sidebar navigation and priority counts

- Keep the existing shared `AdminLayout` and every route. Arrange core links in the user-specified operational order; retain Administrators and Audit Logs under Administration.
- Share pending counts as permission-scoped Inertia props, computed once per page response from existing tables: report counts include only `open` and `under_review`; withdrawal count includes `pending`. Return no count to admins lacking the related permission. No schema or endpoint changes.
- Persist desktop collapse in local storage. Keep tablet/mobile navigation in the existing drawer; lock document scrolling while open and restore focus/scroll when it closes.
- All navigation entries, including Dashboard, must be filtered by their route permission (`dashboard.view` for Dashboard). Counts are nullable and permission-scoped; UI hiding supplements, but does not replace, route middleware.

## 2026-11-11 — Shared responsive table presentation

- Keep each module's existing table data, filters, actions, sorting, and pagination. Reuse one violet visual system across native semantic tables, with keyboard-focusable, horizontally scrollable wrappers on narrow screens rather than hiding columns or changing to fabricated mobile data.
- Standardize status and priority chips with a shared component, using neutral chips except for failed/rejected/urgent attention states; leave non-status cell content and existing action affordances intact.

## 2026-11-11 — Admin typography hierarchy

- Use semantic heading levels as the shared typography source of truth across admin pages. Keep responsive page titles below the previous 30px scale, section headings distinct from body text, and metric values smaller than page titles. Preserve existing 12–14px body, table, and control text sizing.

## Admin user editing (2026-11-11)

- Reuse the existing `users.update` permission and require `users.profile.view` for the edit screen and mutation, since the screen includes private profile data. Existing `users.update` grants remain unchanged.
- Editable data: display name plus existing profile fields (`account_type`, `date_of_birth`, `city`, `occupation`, `bio`). Email, password, status, and authentication fields stay outside this form; status keeps its existing reasoned workflow.
- Require an operational reason and audit the actor, subject, reason, and changed field names. Do not copy potentially sensitive profile values into the immutable audit log.
- Use a transaction and serialize edits by locking the user row; no database migration.

## User account and manual presence controls (2026-11-11)

- Preserve existing `active`/`suspended` status semantics and the current reason-required status-history workflow; expose it as a row toggle only for admins with `users.suspend`.
- Add a nullable/unknown-by-default `presence_status` state (`unknown`, `online`, `offline`) for manual admin override. Do not infer or label it as live device connectivity because the application has no presence heartbeat. Require `users.update` and an audit reason for changes.
- Keep account status and manual presence independent, so suspending a user does not invent or alter online presence.

## 2026-11-11 — Admin user account and manual presence controls

- Reuse existing `active`/`suspended` account status service, `users.suspend` permission, status history, reason validation, and audit records for the table switch.
- Add `presence_status` as `unknown`/`online`/`offline`, controlled by admins with `users.update`; store changes in the audit log and require a reason. Label the feature manual because this repository has no live presence/heartbeat source.
- The repository has no customer authentication/API flow to enforce a suspended status. Do not claim the admin status change blocks customer sign-in until that integration exists.

## 2026-11-11 — Standard centered admin dialogs

- Use one shared `.admin-dialog` style for native modal dialogs: viewport-centered, safe-area-aware, bounded to viewport height, internally scrollable, and responsive in width/padding.
- Keep the mobile navigation as a side drawer. Treat the date calendar and story confirmation as modal dialogs so they share center positioning, focus containment, Escape dismissal, and the same visual shell.

## 2026-11-11 — User last-active source

- Do not derive customer activity from Laravel's shared database sessions: session rows lack a guard identity, and admin/customer numeric IDs can overlap. This can misattribute an administrator's session to a customer.
- Show “Activity not tracked” until an authenticated customer activity writer exists. For manual presence actions, show one inverse-state button: Online when current state is offline/unknown, Offline when current state is online. Preserve existing permission, reason, and audit behavior.

## 2026-11-11 — Admin-managed user profile images

- Store only an internal nullable path in `users.profile_image_path`; keep files on the private `local` disk and stream them through `auth:admin` plus `users.view` and `users.profile.view` permissions. Do not expose the storage path or alter customer/mobile APIs.
- Accept JPEG, PNG, and WebP raster images up to 5 MB and 4096×4096 pixels. Store under a server-generated user-scoped directory/name; serve only those image MIME types with private no-store/nosniff headers.
- Use `public/images/defaults/default-image.png` when no image is saved or image loading fails, then show initials if the default asset also fails. Admin upload/replace runs through the existing reason-required edit/audit flow; audit only the field name, audit image reads without file paths/data, preserve omitted PATCH fields, and log path-free cleanup failures.

## 2026-11-11 — Consistent admin record detail pages

- Use a shared responsive detail page header, section card, and labeled field grid across user, report, story, wallet, and withdrawal record views. Keep each module's permission checks, review controls, audit behavior, and return filters in its existing page.
- Use a compact two-column operational layout where review actions are present, then stack sections and fields on narrow screens. Keep primary identity/status in the page header and supporting metadata/history in clearly titled sections.

## 2026-11-11 — Users list sizing

- Scope the smaller typography and denser table rules to the Users page so shared admin headings/tables keep their existing hierarchy elsewhere. Keep mobile filters in two columns without forced minimum widths, make search/date inputs consistent with 40px actions, and give the account switch a 44×44 interaction target around its compact track.

## 2026-11-11 — Reporter descriptions on detail views

- Admins with the existing `reports.review` permission may view the reporter-submitted description directly on user-report and story-report detail pages. Keep report queue payloads limited to metadata, since full descriptions belong in the case detail view.
- Remove the separate evidence-purpose endpoint and prompt. The later decision below supersedes the original plan to retain a separate participant-identity gate. Render descriptions as escaped React text.

## 2026-11-11 — Report target names and links

- Show reported account names to administrators who already have `reports.review`, as explicitly requested for case review. Link names to `/admin/users/{id}` only when the admin also has `users.view`; the user-detail route continues enforcing that permission.
- Remove the separate identity-purpose form, endpoint, flash payload, and permission definition. Do not delete existing permission rows from databases; the legacy permission is unused after this change. Preserve escaped React text rendering and report-detail authorization.


## 2026-11-11 — Reported story link

- Link the reported story reference to `/admin/stories/{id}` only when the administrator has `stories.moderate`. Keep the existing route permission guard as the security boundary; show plain story text otherwise.


## 2026-11-12 — Withdrawal payout snapshots

- Store request-specific payout snapshots separately from general user profiles so each withdrawal remains bound to the selected destination even if user account details change later. Encrypt account holder, bank name, account number, and IFSC fields with Laravel encrypted casts; keep records immutable through the model and block migration rollback while snapshots exist.
- Reveal full details only via a `withdrawals.approve`-guarded, no-store endpoint after an approver opens the dialog; audit access without recording payout fields. Require the snapshot in the server-side approval service, not only in the UI.
- Seed only synthetic values, marked `is_demo`; the existing checkout has no customer auth/API and cannot yet implement live selection.

## 2026-11-13 — Local demo OTP

- In Laravel `local` and `testing` environments, use a fixed development OTP, persist its keyed challenge through the normal expiry/attempt/one-use flow, skip Twilio, and return a backend notice to both clients. Keep account eligibility and phone-link checks intact.
- In every other environment, retain random OTP generation and configured SMS delivery. The demo path must never be enabled based on a client-supplied flag.

## 2026-11-13 — Indian phone OTP contract

- Normalize user entry to ten national digits in the clients and send the API value as `+91` plus those digits. All App and Website OTP request/verify/link FormRequests enforce the same Indian mobile pattern and return the shared backend validation message.
- After successful OTP request, hide phone/account-link inputs and show six accessible digit boxes. Support sequential entry, paste and backspace deletion from right to left; keep verification authoritative on the API.

## 2026-11-13 — Phone-only registration and managed cities (luvzy-backend)

- Registration requires a backend-issued OTP challenge, then name, active city ID, profile type and adult consent. Email, DOB and password are removed from App/Website signup UI.
- Keep App and Website auth controllers, FormRequests and city endpoints split. Share the challenge, city directory and registration services.
- City options come from active admin-managed rows. Seed important India cities and Kerala district centers; Kochi is the stable default and cannot be deactivated, renamed or moved.
- Preserve legacy `/api/v1/auth/register` compatibility. Phone-only accounts store a random hashed password and nullable email; verified phone values are written internally without broadening User mass assignment.

## 2026-11-13 — OTP-first registration proof (luvzy-backend)

- A valid phone enters the same OTP request/verify flow whether it is an existing or new number. Do not reveal account existence until OTP verification succeeds.
- Existing account verification authenticates normally. A verified unlinked number gets a registration-only token made from ten random decimal digits plus sixteen random alphanumeric characters.
- Persist only a keyed HMAC of the registration token; bind it to the phone fingerprint, client-specific login challenge and ten-minute expiry; cap token guesses at five; consume it atomically when creating the account. The registration UI submits that token and shows no OTP entry.

## 2026-11-13 — Admin city ordering

- Remove manual `sort_order` input. Assign new cities a rank above the current maximum so they appear first.
- Persist drag-and-drop ordering in the existing `cities.sort_order` column. Keep Kochi pinned first because it is the stable default city.
- Apply the same order to the admin list and active registration city directory; audit reorder operations under `cities.reordered`.

- City create/edit no longer asks for a reason. Audit records retain fixed action descriptions and changed values so removing the field does not remove audit coverage.

## 2026-11-13 — Admin city soft delete

- Soft-delete city rows with an additive `deleted_at` column. Keep existing profile foreign keys and city history; exclude trashed rows from city models and registration validation.
- Protect Kochi as the permanent default. Log deletion with before values and a fixed reason; require explicit confirmation in the admin UI.

## 2026-11-13 — Encrypted website signup coordinates

- **Area:** Website phone OTP registration and user profile storage.
- **Decision:** Website registration requires latitude, longitude and browser-reported accuracy; store values in nullable text columns with Laravel encrypted casts. Remove the website-only city API; preserve the app city API and existing city schema for app flows.
- **Rationale:** Replace city selection in website registration while limiting raw coordinate exposure from database reads.
- **Approved by:** User request.
- **Recorded by:** Codex.

## 2026-11-14 — Demo presence users

- Keep demo accounts local/testing only and use `.example.test` emails with random passwords.
- `presence_status` represents manual admin presence, not live activity. Use the existing `public/images/users/women` assets but copy them to private per-user storage paths because admin image delivery requires that path boundary.

## 2026-11-14 — Bootstrap admin seeder

- Read `ADMIN_MAIL` and `ADMIN_PASSWORD` through cached Laravel service config, validate before creating, and assign the seeded `super-admin` role.
- Use `firstOrCreate` so rerunning the seeder does not silently reset an existing administrator's password.
# 2026-11-14 — Admin dashboard uses stored records only

- **Area:** `/admin/dashboard` analytics and UI.
- **Decision:** Derive registration and wallet activity from the existing user and wallet ledger records; use existing permission-aware metrics for moderation, stories, withdrawals, wallet balances, and recent records. Do not present ledger adjustments as revenue or purchases. Mark payment, recognized revenue, and call/chat analytics unavailable until those events are persisted.
- **Rationale:** The schema has no payment attempt, revenue recognition, call, or chat session tables. Displaying generated values would misrepresent the current application state.
- **Approved by:** User request to remove static dashboard values.
- **Recorded by:** Codex.

# 2026-11-14 — Production session cookies default to secure

- **Area:** Laravel website authentication sessions.
- **Decision:** Default `SESSION_SECURE_COOKIE` to true when `APP_ENV=production`, while preserving an explicit environment override.
- **Rationale:** Production auth session cookies should not be sent over unencrypted HTTP by default.
- **Approved by:** User request for robust backend-connected authentication; security review identified the deployment-dependent default.
- **Recorded by:** Codex.

# 2026-11-15 — Dynamic Website Home API scope

- **Area:** Authenticated Website Home discovery, profile actions, community posts, stories, and presence.
- **Decision:** Source Home values and mutations from the Laravel Website API; require active, profile-complete adult eligibility for discovery/member actions; serve member media privately; cap story uploads per account and prune expired/unreferenced media while retaining story moderation records. Preserve Home empty state when no eligible backend data exists.
- **Rationale:** Client fixtures must not represent member listings or persisted interactions. Eligibility, visibility, validation, and data persistence belong to the backend.
- **Approved by:** User request to make Home fully dynamic and secure its endpoints.
- **Recorded by:** Codex.
- **Open policy:** Current age gate validates self-entered DOB. Independent age assurance requires user/product decision.

# Account verification status (2026-11-15)

- Add `users.is_verified` separately from `phone_verified_at`; OTP proof means phone ownership, while this flag is admin-managed account verification.
- New account defaults derive only from validated `account_type`: `boy` true; all other values false. Backfill existing boy profiles as true; existing girls remain false for review.
- Verification changes use the existing `users.update` admin permission and require a reason recorded with before/after values in the audit log.


## User coins-per-minute rate (2026-11-15)

- Store the per-user rate as unsigned integer `users.coins_per_minute`, default 100; admin edits use existing `users.update` + `users.profile.view` authorization and audit-reason flow.

## Random Call candidate eligibility (2026-11-15)

- Return only active, verified, online adult girls whose `coins_per_minute` does not exceed the viewer's summed active coin wallet balance.
- Keep target IDs encrypted in response keys; recheck eligibility on private profile photo requests.

## Conditional Random Call purchase CTA (2026-11-15)

- Expose nullable minimum coins per minute across the same eligible profile set so the client can distinguish insufficient balance from no eligible profiles.

## Random Call uses the website sample wallet (2026-11-16)

- Keep candidate and private-photo endpoints gated by authenticated viewer and current target profile eligibility.
- Do not filter candidates or photo access by wallet_accounts: Random Call and /wallet use the website's explicitly local sample balance, so the client filters returned call rates against that displayed balance.
- This supersedes the previous server-wallet affordability filter for this demo-only flow; real call billing would need a separate server-side balance contract.
# Host plan management — 2026-11-16

- Additive `host_call_plans`, `host_call_plan_selections`, and singleton `host_call_plan_settings` tables; users receive an admin-managed `is_paid_host` flag and nullable current plan reference.
- Plan selection history snapshots package size, all three rates, commission, name/slug and selection timestamp. Plan edits affect future selections; history is preserved. Plans with host assignments or history cannot be deleted.
- Seed defaults with first-insert semantics so reruns do not overwrite admin changes; retain one active default through serialized admin mutations.
- Only active paid female hosts can access selection APIs. Selection accepts `plan_id` only; all rates and commission load from persisted admin plans. Interval defaults to seven days and is admin-configurable.
- Preserve the existing `coins_per_minute_chat` response field for legacy consumers; expose paid-host chat package price and message count under explicit fields.
- Do not introduce buyer debits, call billing, commission recognition or payouts until persisted interaction events, wallet/purchase contracts, cost/tax policy and settlement rules are present. This checkout has none of those integrations.

## Girl registration plan assignment — 2026-11-16

- Assign the active `friendly` plan to a newly registered girl account and snapshot that assignment, but leave `is_paid_host` false. Pricing remains unavailable until an authorized admin separately enables paid-host status; `HostCallPricingService` keeps its existing eligibility gate.
- Show plan assignment for girl accounts in Admin User Edit, including girls who are not yet paid hosts. An admin may change the assigned active plan without enabling paid pricing. Boys cannot receive plans. Registration remains successful when Host Plan tables or the active Friendly plan are not present during rollout.
- In the adjacent Host Plan catalog, remove the pre-existing undefined `$locked` check from `store()` and cover creation of a non-default plan. This restores the create flow needed to manage the approved plan catalog and leaves default-plan exclusivity unchanged.

# Host Earnings and Withdrawal REST API — 2026-11-16

- Reuse `wallet_accounts` as the only withdrawable balance source. The host's `earnings`/`INR_PAISE` wallet is debited atomically at request time; a pending/approved withdrawal therefore stays reserved in the existing ledger, and a rejection posts one idempotent credit.
- Keep pre-existing open withdrawals without a reservation ledger entry encumbered against new requests until reconciled. Do not subtract rows whose reference already has a reservation entry because their wallet was already debited.
- Do not derive interaction earnings from generic admin adjustments. Return interaction analytics as unavailable/null until finalized host commission postings exist. Never revalue coin balances at the current setting.
- Add a host-owned, single bank payout account with Laravel encrypted casts and an append-only audit table containing changed field names only. New/changed details remain pending; `users.is_verified` remains a separate host-profile verification gate.
- Reuse admin withdrawal review. Approval remains review-only; rejection releases reserve. No completed payout API/status mutation without a verified payout provider or approved evidence workflow.
- Reporting periods use Asia/Kolkata calendar days and UTC query bounds, because app timestamps are stored under the existing UTC application timezone.


# Cities module removal — 2026-11-16

- Keep profile `city` as free text because location remains used by registration, profile display, and discovery. Migrate any referenced city name into blank profile text before removing `city_id`; do not remove profiles.
- Remove the dedicated App city-list route. App phone registration now requires free-text `city`; Flutter needs a separate client update before rollout. Do not modify the separate website or Flutter repository.
- Retain old City migrations because the configured local migration table records them as applied; an additive cleanup migration is the safe upgrade path.
- Gate destructive cleanup with `CITIES_MODULE_DROP_APPROVED=yes` outside test environment. Require a verified pre-migration backup and deployment/client preflight; migration down is deliberately blocked because dropped city IDs/catalog rows cannot be restored from schema alone.
- Remove `cities.manage` from seeder definitions and delete its permission/pivot row during the forward cleanup. Preserve historical admin audit rows.
- Treat null, ASCII whitespace, control whitespace, and Unicode separator-only profile city values as blank during backfill; classify in PHP so behavior does not depend on database-specific `TRIM` semantics.

## Host plan assignment locking — 2026-11-16

- Serialize host assignment and self-selection with catalog edits using a consistent settings-before-plan lock order. Admin user update and host self-selection lock the user first, then settings, then plan; catalog writes lock settings and plan rows. This prevents stale default/active checks and avoids the inverse settings/plan lock deadlock.
- Admin assignment resolves the current active default only while holding the settings lock. Assignment checks and snapshots the locked plan row inside the same transaction.
- Host Call Plan slugs remain globally unique, including soft-deleted plans, because the existing database unique index includes deleted rows. Validation matches that constraint; seeding retains `withTrashed()` lookup behavior.
## Admin user phone and password editing — 2026-11-17

- Phone-number updates require both existing user-edit/profile-view authorization and `users.contact.view`; the form omits phone data entirely for admins without contact permission.
- Phone numbers use the existing `+91[6-9]XXXXXXXXX` format and the database uniqueness constraint. Any changed number clears `phone_verified_at`.
- Password updates are optional and require a 12-character minimum plus confirmation. Laravel's `hashed` cast hashes the new value. Audit metadata contains only `password` as a changed-field name; never record the submitted value.
- Password changes rotate `remember_token` and delete Sanctum API tokens.

## Admin user phone-only editing — 2026-11-17

- Follow-up correction: keep `/admin/users/{id}/edit` limited to phone updates for contact data; do not expose password fields or accept password changes through this update path. Use the existing separate password-management flow.
- Phone-number updates still require `users.contact.view`, use the existing `+91[6-9]XXXXXXXXX` format and uniqueness constraint, and clear `phone_verified_at` when changed.

## Authenticated user profile photo payload — 2026-11-17

- Add the user’s own profile-photo URL to both customer auth payloads. It targets the existing authenticated photo endpoint.
- Allow an active account to retrieve its own image without discovery eligibility; requests for another user’s image still require eligible-counterpart authorization.

## Viewer-specific active profile API — 2026-11-17

- Derive the listed profile type from the authenticated viewer (girl → boy; otherwise girl). Never trust a client-supplied target type.
- Apply the same counterpart constraint to listing, like, and private photo routes. Keep existing `/active-girls` routes as compatibility aliases; add canonical `/active-profiles` routes.


## Gender-specific account defaults at registration — 2026-11-17

- Set all newly registered customer accounts to `status=active`.
- Set `is_verified=true` for boys and `false` for girls at both registration entry points. Admin verification remains the path for girls.
- Set girls' initial `presence_status=online`; boys use `unknown` and the website exposes no presence switch for boys.

## Active Boys list eligibility — 2026-11-17

- For girl viewers, include every active profile with `account_type=boy`; report `online=true` and `verified=true` in this list regardless of legacy stored flags.
- Apply matching boy-specific authorization to Active Profile photos and likes so included results work end to end. Existing girl eligibility remains unchanged.

## Dedicated persisted interests — 2026-11-17

- Store member-to-member interests in `interests` with unique sender/recipient pair, timestamps, cascading user foreign keys, and a received-interest index.
- Backfill existing `user_interactions.type=interest` rows during migration, then remove those legacy rows. Route all existing Home interest reads/writes through the dedicated model/table.
- Girl viewers see Interest/Interested toggle and chat on Active Boys; no video/audio call actions.

## Backend-owned action toast payloads — 2026-11-17

- Backend emits `{toast: {type, title, message}}` for API mutations and API exceptions. Frontend displays only this payload; it contains no static success/warning toast copy.
- Local demo-only actions do not fabricate server success; they produce no action toast because their state remains browser-local.


## 2026-11-17 — Active Boys Interest uses favorite state

- Keep `user_interactions.type=like` as the canonical favorite for girls viewing boys. Active Boys Interest is the single UI control and calls the existing reversible favorite endpoint; omit the separate heart there.
- Read legacy girl-to-boy rows from `interests` as favorite state for compatibility, and delete the legacy row on the next favorite toggle.
- Serve Home favorites through authenticated `GET /home/favorites`. Return eligible opposite-gender profile display fields and opaque profile keys; keep raw account IDs out of this new feed.
- **Approved by:** User request.
- **Recorded by:** Codex.

## 2026-11-17 — Featured Spotlight architecture

- Use a unique `(spotlight_date, gender_category)` slot row as the database allocation lock; boy and girl slots remain independent. Booking dates and ledger entries retain cancelled/refunded history.
- Calculate package prices server-side: 1/3/7 consecutive days use configured package amounts; all other selected-date sets use configured custom per-day price. Store rate and discount snapshots on purchase.
- Derive active/expired visibility from confirmed bookings and the configured timezone; no scheduler is required for correctness.
- Archive legacy featured user IDs/name/category before dropping `users.is_featured`. Refuse migration rollback after bookings exist to avoid deleting financial history.
- Do not expose the demo-only browser coin purchase as top-up; no production coin-purchase endpoint is present, so insufficient balance stays unpaid and unchanged.
- **Approved by:** User's Featured Spotlight prompt.
- **Recorded by:** Codex.

## 2026-11-17 — Active-profile adult eligibility and incomplete registration

- Reject viewers and targets with a known DOB under 18 from Active Profiles, favorite mutations, and protected profile-photo access. Require active accounts and recognized boy/girl profile types for the viewer.
- Keep DOB-null profiles eligible for Active Profiles when registration accepted adult consent; verified-phone registration intentionally leaves DOB blank and the user explicitly requested these boys remain discoverable before profile completion. Do not require a city or complete discovery profile for this listing.
- The Home favorites preview renders every favorite returned by the backend and has no link to the mock-backed Matches page.
- **Approved by:** Existing user requests for adult-consent registration, incomplete-profile Active Profiles browsing, and displaying online verified boys.
- **Recorded by:** Codex.
# 2026-11-17 — Dynamic Stories architecture

- Keep the existing `stories`, `story_reactions`, `story_comments`, `story_reports`, report history, private local storage, admin Story Reports, and hourly prune infrastructure.
- New submissions enter `pending`; approval sets `approved_at`, `published_at`, and the snapshot `expires_at` using current configurable story lifetime. Existing active rows are grandfathered rather than silently hidden.
- Enforce visibility in feed and private media authorization, independent of scheduled pruning. Automated moderation is not configured; human approval is mandatory.
- The audit found no separate follows table or API. Reuse `user_interactions` with the explicit `follow` type and return only those IDs for the Following filter; do not merge likes/interests into Following.
- Preserve the current Stories/home viewer and comments sheet styles. Replace their fixture/local-only data and wire state to server responses.


## 2026-11-17 — Dynamic Stories

- Extend the existing story/report domain with additive schema changes; new uploads remain pending until a permitted admin approves them. Public visibility is approval- and expiry-filtered in backend queries.
- Start each story lifetime at approval/publication; retain existing expiration timestamps when changing defaults. Persist timestamps in UTC.
- Keep submitted media on private storage and authorize media delivery through the story API. No automated moderation provider was present, so use human approval and do not fake automated checks. Optional ffprobe validation is fail-closed for videos.
- Reuse existing `user_interactions` with explicit `follow` type for Following; it remains distinct from likes/interests. Persist reaction, view, report, comment, and one-level reply state with database constraints/idempotency.
- Preserve the existing Stories visual structure and add dynamic loading, pending states, and actions around it.


## 2026-11-17 — Dynamic Chat allowance policy

- Use the receiving girl's currently assigned active Host Plan to snapshot the boy's initial included allowance when the boy/girl conversation is first created. Existing conversations never gain a new free allowance from refreshes or plan changes.
- Consume one allowance only for each successfully persisted boy-to-girl text message. Girl replies, calls, reads, failures, and idempotent retries consume none. Track grants separately per conversation so one boy's usage with one host does not affect another host.
- When allowance is exhausted, extension purchase uses the receiving girl's current active plan's configured `chat_message_limit` and `chat_coins_per_package`. Earlier grants and wallet ledger entries keep their plan/pricing snapshots.
- The only current call controls are local previews and there is no real coin top-up API. Chat call dialogs must not enter local preview as if they were real calls; payment top-up cannot be made functional without an actual provider flow.

## 2026-11-17 — Dynamic Chat REST and allowance policy

- One unique conversation per boy/girl pair. An included message allowance is snapshotted once from the receiving girl's assigned active Host Plan when the conversation is first opened; reopening or refreshing does not reset it.
- Each successfully persisted boy-to-girl text consumes one message. Girl replies, failed sends, idempotent retries, calls, and read receipts do not consume allowance.
- Extension purchases use the girl’s current active Host Plan package count and coin price; existing grant snapshots and consumption remain unchanged after plan or rate changes.
- Use existing wallet accounts and immutable wallet ledger. Require server confirmation, transaction locking, idempotency, balance checks, and one transaction for extension grant/debit/ledger.
- No real member coin top-up or call-signaling endpoint exists. Keep top-up unavailable at insufficient balance; preserve the current call confirmation popup but disable call start with a clear status instead of charging or faking a call.
- Keep low-message threshold and aggregate, content-free messaging metrics in the existing Host Plans admin module. Do not expose message bodies to admins.


## 2026-11-17 — Chat contact-detail blocking

- Enforce contact-detail policy in the backend send path so direct API clients cannot bypass the website check. Reject before writing the message or consuming a Host Plan allowance; return a field-level validation message for the website to display.
- Detect email addresses, URL/domain text, @handles, phone-like digit sequences (including common spacing and spelled-out English digits), and contact handoffs naming common social platforms. Normalize compatibility characters and remove zero-width/bidi control characters before matching.
- Do not store or log rejected message bodies. Treat filtering as deterrence, not a complete ban: encoded/coded content and communication outside the text message API remain outside coverage. Review false positives and circumvention before rollout.


## 2026-11-17 — Manual member media review

- Use one safe-default-on `story_settings.media_review_required` control for new member Story media and member profile-photo submissions. Enabled means private/pending until admin approval; disabled means future submissions publish immediately. Toggling the setting does not transition existing pending content.
- Reuse the Stories pending/approve/reject workflow. Keep the prior approved profile photo active while a replacement is pending or rejected. Store member profile-photo submissions on the private local disk; serve pending profile photos only through a `users.profile.moderate`-authorized admin route. Existing Story owner/admin access rules remain in place.
- Record profile-photo decisions in the admin audit log with a required reason. A trusted admin user-edit upload is treated as already reviewed; replacing a profile image clears any older pending member submission.
- This implements human review only. Do not describe the toggle as an automated nudity classifier; none is configured. Text posts do not accept media.
# 2026-11-17 — Default-on automated nudity scan

- Use Amazon Rekognition moderation for image and video uploads; use its confidence-scored moderation labels and keep the scan threshold at 75% for the initial rollout. Do not treat model output as an exhaustive guarantee.
- Clean scans publish immediately. Nudity-related labels over threshold, provider/configuration errors, and queue failures remain private and enter the existing admin review queue. Disable scan => direct publish for new uploads.
- Images use synchronous `DetectModerationLabels`. Videos use Rekognition Video's asynchronous `StartContentModeration` / `GetContentModeration` against a temporary private S3 object; queued checks keep video private until a terminal result. This requires AWS credentials, a configured bucket/region, database queue, and a running queue worker.
- Exclude swimwear/underwear and lip-kissing labels from the nudity hold policy to limit false positives on ordinary non-nude uploads. Admin decisions remain final and audited.
- Keep flagged media available to the uploader only through authenticated owner flows and apply a visible blur with a review/scanning status. Admin review media stays permission-protected, private, and unblurred.
- **Superseded by user on 2026-11-17:** Do not add paid automated nudity scanning. Keep the existing safe-default-on `media_review_required` manual approval control and its upload privacy behavior.


## 2026-11-20 — Story upload size defaults

- Set fresh-install story limits to 10 MB images and 40 MB videos. An additive migration raises only the untouched prior pair (2 MB / 35 MB), preserving administrator-customized settings.
- Keep effective limits capped by PHP and the request body size. The website validates against the settings endpoint and surfaces upload/type/size/network errors; server PHP and proxy limits must permit the request before those configured maxima are reachable.

## 2026-11-19 — End-to-end completion: payments, calls, earnings, account safety

- **Coin purchases (Razorpay Test Mode).** Orders are created server-side from an active package; the client never sends an amount. Coins are credited exactly once per purchase, by whichever arrives first of the signature-verified client callback (HMAC-SHA256 of `order_id|payment_id` with the key secret) or the signature-verified webhook (HMAC of the raw body with the webhook secret, deduplicated on `X-Razorpay-Event-Id`). A capture is credited only while the purchase is still uncredited. A second captured payment on the same order is recorded as a duplicate payment for admin refund, not credited again. Credentials come only from the environment; without them, the purchase endpoints return 503 and nothing is simulated.
- **Refund clawback.** A refund claws back coins proportionally, only against the payment that funded the purchase. The clawback is clamped to the member's current balance (no negative balance), and any shortfall is recorded. Admin refunds use `X-Refund-Idempotency`. An unknown gateway outcome is held for reconciliation, never assumed failed. Disputes are recorded on the purchase.
- **Call billing.** Billing is prepaid per started minute. Minute 1 is debited on accept, and minute n+1 once the elapsed time reaches n×60 s, with microsecond precision. `funded_until` marks the end of paid time. The call ends at `funded_until` when the caller cannot pay, and the Agora token TTL is capped at `funded_until` + 60 s, so an unpaid client cannot keep media running. Other end conditions: an unanswered ring times out as missed, and a heartbeat older than 60 s ends the call as `connection_lost`. The sweeper (`calls:sweep`) runs every minute with an overlap lock. (see 2026-12-24: short call refund)
- **Host earnings.** Earnings = coins × `coin.inr_per_coin` × commission %, rounded half-up to paise. The coin value and commission are snapshotted when the call or chat extension starts, so later setting or plan edits never change past earnings. Only paid hosts with an active plan earn. Open product item: no holding period, and no reversal of host earnings when a purchase is refunded or charged back.
- **Random calls.** Random calls keep the original website flow (type → shuffle → "It's a match!" → start). The call goes to exactly the shown host via `POST /calls {random:true, profile_key}`. A host who is no longer a valid random candidate returns one 409 asking the member to shuffle again. `random:true` without a `profile_key` keeps the server-picked behaviour (used by the app).
- **Call history removal.** Removing a call from history is per participant (`caller_hidden_at`/`callee_hidden_at`), for terminal calls only. Rows are never deleted, so billing, earnings, admin reports and the other participant's history are unaffected.
- **Inactive accounts.** The `member.active` middleware is on every authenticated member API route. A non-active account gets 401: the current token is revoked, the web session is invalidated, and the member's ringing and ongoing calls are ended after billing is settled. A member-initiated account closure sets status `suspended`, because no separate `closed` status exists. Legal review of the privacy-policy deletion wording is still open.
- **Notifications.** Event notifications are always stored in the member's inbox. `notifications_enabled` gates only campaign (marketing) notifications.
- **Accepted copy changes.** The UI keeps the same layouts, classes and styles. Only copy that described demo or sample behaviour now describes the real behaviour (for example "Sample wallet balance" became "Wallet balance", and the iOS photo-library usage string no longer says "demo"). Premium membership and the Settings toggles "Visible in Explore" and "Quiet mode" have no backend. They stay local or disabled rather than faked.

## 2026-11-20 — Instant story publishing and admin story controls

- **Publishing.** At the user's request, member stories publish instantly. `media_review_required` now governs only profile photos. Legacy pending stories remain reviewable.
- **Compensating controls.** A story is auto-hidden after reports from N distinct active members (`STORIES_AUTO_HIDE_REPORT_THRESHOLD`, default 3; it never re-hides after an admin shows the story). Admins can hide/show (`stories.remove`) and soft delete with a required reason. All actions are audited and recorded in story history.
- **Retention.** Soft-deleted story media is kept indefinitely for audit and recovery. There is no restore endpoint yet.
- **Metadata stripping.** Story images and videos and member/admin profile photos are re-encoded or remuxed to strip EXIF/GPS. A failure rejects the upload (422) rather than storing raw media. Existing profile photos can be cleaned once with `php artisan media:strip-profile-images --dry-run`, then a real run.
- **Blocks.** Blocks now hide members both ways across /home lists, interactions, profile and photos, favorites and story comments. API 404 bodies are generic (`Not found.`).
- **Favorites.** Every favorite stays listed. `id`/`can_open` are set only when the profile opens, so the card links to `/home/profile/{id}`.

## 2026-11-20 — Media rate limit

- Image and media GET routes (profile, active-profile, random-call and spotlight photos, story media) use a separate `member-media` limiter (600/min per member) instead of `api` (120/min). The `api` budget stays for data calls.

## Story upload audience invalidation — 2026-11-20

Successful story uploads and nested story writes share the same `stories` invalidation to the opposite account-type audience. The upload endpoint is an exact `/api/v1/home/stories` route, so match it explicitly alongside nested routes. Feed refresh stays silent; Reverb and a queue worker are required for delivery.

## Likes, favorites, and story interaction realtime audiences — 2026-11-20

- Persisted profile likes/favorites and interests notify the target once per unread action; removals do not notify. The notification service broadcasts a private `notifications` invalidation to the recipient. Existing page invalidations update the actor's likes/favorites views.
- Story uploads/deletes affect the opposite account type. Story reactions and comments affect viewers of the existing story, who share the reacting/commenting member's account type; the story owner receives a direct private invalidation. Skip a duplicate direct actor event when the actor is already in that audience.

# 2026-11-20 — Realtime chat unread count

- Expose a small authenticated `GET /api/v1/chat/unread-count` response backed by the existing `(recipient_id, read_at, conversation_id)` index. Avoid fetching/eager-loading a paginated conversation list merely to render the global badge; count all unread messages for the current member.
- Refresh the count on the existing `chat` page-update event. Keep a 15-second fallback only while Reverb is disconnected. Render the same accessible unread badge on desktop and mobile Chats navigation and share the count with Home activity.
- Approved by: user request.

# 2026-11-20 — Realtime Home active-user refresh

- Keep Home active cards/counts current using the existing `presence`, `profiles`, and `home` private-channel resource events. Member presence writes already publish to the opposite account-type audience.
- Admin presence, account status, verification, profile, and ordering changes must publish resource-only invalidations after commit to each affected opposite-role audience. If account type changes, invalidate both old and new audiences.
- Refresh through a fresh abortable active-profiles request, preserving loaded cards during the request. Poll every 15 seconds only while Reverb is disconnected.
- Approved by: user request.

# 2026-11-20T11:28:07Z — Coin package demo checkout

- Replace the membership preview navigation with the existing dynamic coin package/wallet page; keep `/premium` and `/coin-packages` as redirects to `/wallet`.
- Dummy purchases are authenticated, throttled, server-side, and idempotent. Snapshot the active admin-managed package and credit through the existing locked wallet ledger.
- Mark demo provider records distinctly, exclude them from real payment revenue aggregates, and make them non-refundable through Razorpay. Enable by default only when `APP_ENV` is `local` or `testing`; `COIN_PURCHASES_DUMMY_ENABLED` can override.
- Approved by: user request for dummy payment pending later payment integration.

## 2026-11-20 — Story upload PHP limits in local development

- **Decision:** Start Laravel's development API with `upload_max_filesize=40M` and `post_max_size=42M` PHP overrides.
- **Reason:** The active Herd PHP defaults were 2M/2M and rejected story uploads before Laravel. The override supports the configured 10 MB image and 40 MB video limits plus multipart overhead without changing global PHP settings or database content.
- **Scope:** Composer development startup only. Production PHP and proxy limits still need matching deployment configuration.

## 2026-11-20 — Stories ask incomplete profiles to finish Edit profile

- **Decision:** Keep the stories rule (viewer/poster needs an 18+ date of birth and a city). `GET /stories/settings` now returns `profile_complete`; the feed and upload 403s carry "Add your date of birth and city in Edit profile to see and share stories." The website shows "Complete your profile to use stories" with a link to `/edit` instead of a failing create dialog, and loads the upload limits even when the feed fails.
- **Reason:** Every local member (registration leaves DOB and city blank) got a generic "Stories are taking a moment" error and an upload dialog that could never publish.
- **Open:** Active profiles and favorites now allow a blank DOB/city (decision of 2026-11-20 above); stories still do not. Relaxing stories the same way is a product/safety call for the user.
- **Dev server:** `-d` flags on `php artisan serve` never reach its `php -S` child, so the composer `dev` server entry now runs `php -d ... -S` from `public/` directly.

## 2026-11-20 — Stories use the profiles age rule (supersedes "Stories ask incomplete profiles to finish Edit profile")

- **Decision (user-approved):** stories no longer need a date of birth or a city. A member who confirmed 18+ at sign-up (`adult_consent` is required by all three registration requests) may view and post stories with a blank date of birth. A saved date of birth under 18 is refused: 403 "Stories are only available to members aged 18 or over.", and that owner's stories are hidden from everyone except the owner. `GET /stories/settings` returns `eligible` (replacing `profile_complete`); the website shows "Stories aren't available" only when `eligible` is false.
- **Unchanged:** opposite account type, blocks, hidden/soft-deleted stories, the `is_verified` owner rule (new girls need admin verification before others see their stories), and the paid-host call-plan rule.
- **Also:** `HomeController::profilePhoto` answers 404 instead of 500 when the photo file is missing.
- **Not changed:** Featured Spotlight still requires an 18+ date of birth (`/spotlight/current` 403 for blank DOB).

## 2026-11-21 — Story circles show the latest story

- **Decision (user request):** in the Home stories row, a member with an active story shows their latest story in the circle (an image, or the first frame of a video via `#t=0.1`); with no story the circle shows the profile photo (or initial). This applies to "Your story" and to other members. If the story media cannot load, the circle falls back to the profile photo, then the initial (`StoryRingCover` / `PhotoOrFallback` in luvzy-website `src/app/App.tsx`). Styles were appended to `overrides.css`.
- **Verified:** Vitest home 39/40 (the remaining failure is the earlier hero-skeleton test). On the real stack, a boy's photo story showed on Your story and a girl's video story showed its first frame (readyState ≥ 2); a 390px viewport had no overflow. The temp accounts were deleted.

## 2026-11-21 — Story viewer uses an Instagram-style side rail
- Decision: the story viewer shows a right-side rail over the media: heart (tap = like with ❤️, or take back any reaction; press and hold, right-click or the Up arrow opens the six-emoji tray), comment bubble with count, and ⋯ (Report/Block, or Delete for own story; moved from the header). Counts use compact numbers (10.8K). The bottom bar is "Add comment…". The story pauses while the tray is open; Escape closes the tray before the story.
- Why: the user asked for "like only, other reactions on long press" and Instagram-like options.
- Not added: share, repost and save, which have no backend support (they would be dummy buttons).

## 2026-11-21 — Explore search keeps the field while searching
- Decision: the Explore/Matches page shows the full-page skeleton only on the first load. Later searches keep the heading, search field and filters mounted and show loading cards in the results area only, with a spinner in the field; a background (realtime) refresh of the same search keeps the current results. Searches wait 350 ms after typing stops. The field has a × clear button (Escape also clears) and the empty state names the search and offers "Clear search".
- Why: each keystroke replaced the whole page with the skeleton, unmounting the input, so focus was lost after one letter.

## 2026-11-21 — Home shows "Liked you" instead of "Your favorites"
- Decision: new `GET /api/v1/home/likes-received` (HomeController::likesReceived) lists members who liked me (`user_interactions` type like) or showed interest in me (`interests`), newest first, with `liked_you`, `interested_in_you`, `received_at`, `liked_back`. Same visibility rules as Explore/profile(): active, verified, opposite type, adult (girls need a DOB), paid hosts with a plan, no block either way; viewer under 18 gets 403. Paginated (per_page ≤ 100), `q` searches name/city/occupation.
- Website: Home's favorites section became "Liked you" (newest 3, "View all likes" → /likes); Today's Activity shows "N Liked You" → /likes; /likes became the full "Liked you" page (search keeps focus, infinite scroll); the Profile page "Liked you" row uses the same count. Favorites remain on /matches.
- Why: the user asked to prioritise who liked/was interested in them over their own favorites.
- Review: security found nothing exploitable; reviewer findings fixed (hero no longer waits on likes, "–" instead of 0 on error, mutual badge wording, /likes refresh topics, Profile row meaning). No migration (indexes `user_interactions_received_idx`, `interests_received_idx` already exist).

## 2026-11-21 — Admin story actions ask for confirmation and update member pages live
- Decision: admin story Show/Index pages confirm every action before sending it (new `AdminConfirmDialog`; Hide/Show, Approve/Reject/Remove with the reason echoed, comment removal; Delete keeps `AdminReasonDialog`). Focus starts on Cancel.
- Realtime: new `App\Services\Stories\StoryPageUpdates::storyChanged()` sends `MemberPageUpdated` (`stories`, `home`) to the story owner and to the opposite profile type after commit; called from StoryModerationService (visibility change, soft delete, every status transition), admin comment removal, and AutoHideReportedStory. Broadcast failures are reported, never fail the action.
- Website: the open story viewer keeps the same story when the feed refreshes; if it vanished it moves on (or closes when the member has none left) with a "Story no longer available" toast.
- Blocker: the admin JS bundle (public/build, built 2026-11-20) cannot be rebuilt while the uncommitted `resources/js/app.tsx` imports `@laravel/echo-react`, which is not installed. The confirmation dialogs are in source but not in the served bundle until that is resolved.

## 2026-11-21 — Confirmation before every admin write action; admin bundle rebuilt
- Decision: every data-changing admin action now opens `AdminConfirmDialog` (or an existing reason dialog) before any request: stories (hide/show, moderation, comment removal, settings), host plans (create/update/delete — replaces window.confirm — and interval settings), coin packages, coin economy (settings, expenses, mark paid), notification templates and campaigns (create/update/send/cancel), administrators (role, permissions), users (edit save, status), wallets (credit/debit), withdrawals (approve/reject), payments (refund), profile photo review, user and story reports, Spotlight (cancel, blocks, settings). Native `<dialog>` forms hand off to the confirm (closed, then reopened on Cancel/error with values kept). Escape in the confirm closes only the confirm.
- Deliberately not confirmed: sign out, drag/arrow reordering (users, coin packages), filters/search/pagination, read-only previews (coin estimate, payout details), CSV export.
- With the user's approval: installed `@laravel/echo-react` and `pusher-js` in luvzy-backend (pnpm; package.json + pnpm-lock.yaml changed) so the uncommitted app.tsx `configureEcho` compiles, and rebuilt public/build with `npx vite build` (`pnpm build` stops on pnpm's ignored esbuild build-script check). Old bundle backed up at /tmp/lvz-public-build-backup.

## 2026-11-21 — Story settings reach member pages live
- Saving /admin/stories/settings now broadcasts `MemberPageUpdated` (`stories`, `home`) to both member audiences (`StoryPageUpdates::settingsChanged`, after commit). The website re-reads `/home/stories/settings` (now `cache: 'no-store'`) on that event, so the story viewer's like/comment buttons and "Add comment…" bar appear or disappear without a reload; an open comments sheet or reaction tray closes when its setting is switched off.
- Verified: AdminStoryRealtimeUpdatesTest 7/7, storyRealtime vitest 5/5; real stack — toggling reactions/comments in admin updated an open viewer in ~1.2 s; original settings (stories on, comments off, reactions on) restored; temporary members/admin deleted.

## 2026-11-21 — Story viewer owner row with Interest
- The story viewer shows the owner (photo + name, long names cut with "…") bottom-left, reel style; it links to `/home/profile/{id}` (own story: `/profile`). Next to it an Interest button sends/withdraws the same `interest` interaction as the profile page's "Send interest" (shows "Interested" when already sent; optimistic with rollback). The top bar keeps only "city · time" and close; Follow moved into the ⋯ menu (Follow/Unfollow name).
- Backend: story payload adds `interest_sent` (subquery on `interests` in the feed, query fallback elsewhere) and `author.can_open` (same rules as GET /home/profiles/{id}: e.g. a girl without a saved birth date can post stories but her profile and interest are unavailable). When `can_open` is false the name is plain text and Interest is hidden, instead of leading to "Profile unavailable"/404.
- Open question for the product owner: whether girls without a saved birth date should become openable/interest-able (would change Explore/profile age rules).

## 2026-11-21 — Starter coin packages seeder
- `Database\Seeders\CoinPackageSeeder` (also called from DatabaseSeeder) adds Starter (100 coins, ₹20), Popular (500 + 50 bonus, ₹100, "Most popular") and Best Value (1000 + 150 bonus, ₹200, "Best value"), active, INR, priced at the seeded coin value ₹0.20/coin. Non-overwriting by `code`; display_order appended after existing packages. Run locally with `php artisan db:seed --class=CoinPackageSeeder`; the member API `/api/v1/wallet/packages` returns all three. Tests: CoinPackageSeederTest (3).

## 2026-11-21 — Explore/Matches cards use the Home "Active" card
- `ExploreProfileCard` now renders Home's `nc-dashboard-person` card: Online/Offline badge, heart (girls, `like` interaction) or Interest pill (boys, `interest`; withdrawing also removes a Home-style `like`), name + ✓, Video Call, audio and a chat link (boys: chat only, as on Home). Tapping anywhere except those buttons opens `/home/profile/{id}`. Optimistic toggles with rollback.
- API: `GET /home/explore` rows add `liked` and `interest_sent` for the viewer (ExploreInteractionStateTest). e2e selectors moved from `.nc-explore-card` to `.nc-explore-person`.

## 2026-11-21 — One "interested" state (like = interest)
- Problem: Home/Explore hearts saved a `like`, the profile page and story button an `interest`, so a profile showed "Send interest" after the heart was tapped.
- Decision: a like or an interest both mean "interested" for both profile types. Backend: active profiles, favorites/Matches, explore `favorites_only` and the story `interest_sent` count either; the Home heart's like endpoint clears any interest. Website: `setMemberInterest()` sends `like` for girls (the heart) and `interest` for boys, and withdrawing removes both; the profile page shows "✓ Interested" (tap to withdraw) when either exists. WebsiteHomeApiTest's favorites rule updated accordingly (boys' interests in girls now appear in Matches).

## 2026-11-21 — No toasts on sign-in and registration
- `ToastHost` ignores toasts while the route is `/login` or `/register` and clears one left over from the previous page; those pages already show every message inline (form error, field errors, OTP notice). Other pages keep toasts. Test: tests/toast.test.tsx.

## 2026-11-21 — Home hero cards
- Back card: the signed-in member's profile photo (initial if none or if it fails to load). Front card: fixed sample image by viewer role, served by the backend — boys see `/images/default/wome_038.webp`, girls `/images/default/man_036.webp` (`HOME_HERO_FRONT_IMAGE`, `backendAssetUrl()` in customerApi). It no longer shows the first online member. Tests: "Home hero cards" in tests/home.test.tsx.

## 2026-11-21 — No random sample photo after sign-up
- Registration used to put a random sample photo (`randomProfilePhoto`) into the browser's local profile only; it was never saved, so after a reload `/auth/me` (no photo) replaced it with the initial. Removed: members see their initial everywhere until they upload a real photo (which, with "Require manual profile photo review" on, appears after admin approval).

## 2026-11-21 — New members start with a sample profile photo (saved on the account)
- Replaces the earlier browser-only random photo. `App\Services\Auth\DefaultProfilePhotoService` (called after commit by every registration path in CustomerRegistrationService) copies a random file from `public/images/users/men` (boys) or `public/images/users/women` (girls) into `user-profile-images/{id}/default/` and sets `profile_image_path`, so it is served by the normal photo route, visible to others, and replaced/deleted by the member's first real upload. Never blocks registration; never overwrites an existing photo. Existing members are unchanged.
- tests/TestCase.php now fakes the `local` disk for every test so registration tests never write into real storage (full suite unchanged: 149 failed / 508 passed with or without it — the failures come from seeders deleted outside this session: CoinRevenueSettingsSeeder, AdminDemoDataSeeder, OnlineOfflineDemoUsersSeeder, CitySeeder).

## 2026-11-21 — Registration location is taken automatically
- Finding: the site already requested location on /register and saved it (encrypted `signup_latitude/longitude/location_accuracy_m`) when the browser granted it; it failed when the browser blocked location or the high-accuracy lookup timed out, and then needed a manual "Retry location".
- Change (AuthPage): one shared lookup that falls back from high accuracy (12 s) to normal accuracy (15 s, cached ≤10 min); retried automatically on the profile step, when the permission changes to Allow, and on window focus; submit waits up to 5 s for a running lookup. Still optional (registration never blocked). Admin does not display signup location (not added). Tests: tests/registrationLocation.test.tsx.

## 2026-11-21 — Registration location asks in a popup
- /register now shows a "Share your location" popup (pre-permission explainer) instead of firing the browser prompt on load; its Allow button triggers the browser prompt. If permission is already granted the location is read silently. Failures show friendly fix steps in the same popup (blocked → site controls; device couldn't locate → macOS Location Services / Wi-Fi; Try again / Continue without location). The red warning text and long notice are replaced by one status line ("Location added · ±N m" / "Location not shared yet · Share location"). Automatic pickup on permission change/focus and the fallback accuracy remain. Tests: tests/registrationLocation.test.tsx (4).

## 2026-11-21 — Approximate location fallback at sign-up (user-approved)
- Root cause verified on the dev Mac: Chrome with permission granted, macOS Location Services on and Wi-Fi on still returns "Position update is unavailable" (code 2) — the Mac is on a JioFi mobile hotspot, which Apple's Wi-Fi positioning cannot use.
- Decision (user chose ipapi.co): when the device cannot locate itself (code 2/3, or no geolocation API), the browser calls `VITE_IP_LOCATION_URL` (default https://ipapi.co/json/, credentials omitted, 8 s timeout) and uses its coordinates with accuracy 10 000 m, flagged approximate ("Approximate location added (from your internet connection)"). Never used when the member blocked location (code 1). This sends the visitor's IP address to ipapi.co. Verified in real Chrome on the hotspot: coordinates saved at sign-up. Tests: tests/registrationLocation.test.tsx (6).

## 2026-11-21 — Location removed from registration (supersedes the location entries above)
- User decision: no location access at all (to avoid paid services). Website sign-up no longer requests browser geolocation, shows no location popup/status line, and makes no ipapi.co call (`VITE_IP_LOCATION_URL` removed from .env.example; tests/registrationLocation.test.tsx deleted). The register API no longer accepts `latitude`/`longitude`/`location_accuracy_m` (ignored if sent) and CustomerRegistrationService no longer writes `user_profiles.signup_*`.
- The `signup_latitude`, `signup_longitude`, `signup_location_accuracy_m` columns and model casts are left in place (dropping them needs a migration; currently no data). The mobile app never requested location.
- Verified: real Chrome sign-up made 0 geolocation calls and 0 external requests; stored location NULL. Test: WebsiteOtpAuthTest::test_registration_does_not_collect_or_store_a_location.

## 2026-11-21 — Demo members seeder (100 girls, 750 boys)
- `Database\Seeders\DemoMembersSeeder`: local/testing only (throws elsewhere); not called from DatabaseSeeder, run with `php artisan db:seed --class=DemoMembersSeeder`.
- Members mirror a phone sign-up (active, profile, empty coin wallet, Friendly plan + selection row for girls) plus birth date 18–34, city, occupation, bio, interests; all verified; 7 in 10 online.
- Reserved phones: girls +917000000001–+917000000100, boys +918000000001–+918000000750; sign in with the normal OTP flow. Idempotent by phone (existing numbers skipped, nothing overwritten).
- Photos from public/images/users/{women|men}, spread evenly, stored like DefaultProfilePhotoService (`user-profile-images/{id}/default/…`) but hard-linked (copy fallback) to avoid ~1 GB of duplicates; deleting one member's photo removes only its link.
- order_number is set explicitly because DatabaseSeeder runs without model events.

## 2026-11-21 — Log out in the website header menu
- `luvzy-website`: the header menu (`nc-site-menu`) ends with a full-width "Log out" button (rose, LogOut icon), no confirmation. Shared `useSignOut` hook (server logout first, then local sign-out and go to `/`; on failure a toast and the member stays signed in; double taps ignored) now used by the menu and the profile page's Sign out. Styles appended to overrides.css.

## 2026-11-21 — Admin user page shows all member details
- New `App\Services\Admin\AdminUserDetailsService`, passed as `details` to `Admin/Users/Show` (existing `user`, `can`, `filters` props unchanged).
- Sections and the permission each needs (same permission as the matching admin page): account, calls/chat/plan settings and activity counts (users.view); contact (users.contact.view); profile incl. DOB, bio, interests, photo review (users.profile.view); wallet (wallets.view); coin purchases (payments.view); withdrawals + payout account bank name/last 4, girls only (withdrawals.review); calls (calls.view); chat counts (conversations.view); stories (stories.view); reports (reports.review); spotlight (spotlight.view). Latest 5 items per list, each linking to its admin page.
- Never sent: message text, full bank account number/IFSC, OTPs, passwords, tokens, IP addresses, sign-up coordinates.

## 2026-11-21 — Manage status, presence and verification from the admin user page
- `Admin/Users/Show` Account section: Suspend/Reactivate (users.suspend), Make online/offline for girls (users.update; boys shown "Always online", as the API rejects offline for boys), Verified switch (users.update). Same existing PATCH endpoints as the users list; each asks for a reason (10–1000 chars) then an AdminConfirmDialog. Controller now passes `can.managePresence` / `can.manageVerification`.

## 2026-11-21 — Website avatars always perfect circles
- `luvzy-website/src/app/overrides.css`: `.avatar-top` gets `overflow:hidden`, `aspect-ratio:1/1`, `flex:none`; its `img` is absolutely positioned to fill with `object-fit:cover` (focus slightly above centre for faces). Portrait photos previously spilled out (38×38 circle with a 36×54 image), looking oval. Chrome check: header 38/36/31 px and profile 64 px avatars measure square at 1280/740/430/360 px widths.

## 2026-11-21 — "Girl is online now" alerts for boys
- `App\Services\Notifications\GirlOnlineAlerts`: when a girl's presence goes from not-online to online (website `PATCH /home/presence` or admin `UserPresenceService`, after commit), every active adult boy (DOB empty or 18+) gets an inbox row (`type=member_online`, `data.member_id`, `dedupe_key=member-online:{girlId}`). Offline changes, boys going online and girls as recipients never notify. Girl must be listed (active, verified, online, 18+ DOB).
- Guards: 10-minute per-girl cooldown (cache key `girl-online-alert:{id}`); no new row for a boy whose previous alert from her is still unread; blocks either way skipped.
- Delivery runs after the HTTP response (no queue worker needed), keyset-paged by user id in batches of 500 (offset paging skipped boys because each saved batch changes the filter). One realtime hint `member.page.updated {resources:[notifications]}` goes straight to the broadcaster on `App.Members.boy` (not queued) so bells update in ~1 s.
- Website: header inbox refresh shows a toast for newly arrived unread `member_online` items (never for ones present at first load); tapping it in Notifications marks it read and opens `/home/profile/{id}`.
- These alerts ignore `notifications_enabled` (same rule as other system notifications: that flag only gates admin campaigns).

## 2026-11-21 — Girls' Online/Offline switch with confirmation
- `luvzy-website`: header status for girls is now a real switch (track + thumb + "Online"/"Offline"; label hidden ≤740 px, switch stays). Tapping opens `PresenceConfirmDialog` ("Go online?" / "Go offline?", plain Cancel / confirm, no reason; Cancel focused, Escape/backdrop cancel); only confirm calls `PATCH /home/presence`. The Settings "Show online status" row uses the same confirmation.

## 2026-11-21 — Girl online alerts: every arrival notifies (supersedes the cooldown/unread guards above)
- User wants a new notification and a higher unread count each time a girl comes online. Removed the 10-minute per-girl cooldown and the "skip while previous is unread" rule. Saving "online" while already online still sends nothing (not a new arrival). `dedupe_key` stays as a tag only.
- Delivery now uses Laravel `defer()` instead of `dispatch(...)->afterResponse()` (the latter's terminating callbacks are never cleared, so in a long-lived app/test they re-run earlier deliveries).
- Website: while the realtime socket is not connected, the header bell re-checks the inbox every 10 s (tab visible only), so counts and "online now" pop-ups still arrive without Reverb; with Reverb running they arrive in about 1 s.
- Root cause of "not instant" in the report: Reverb (port 8080) was not running; start it with `php artisan reverb:start` or `composer dev`.

## 2026-11-21 — Notification count updates live on every page, no "online now" pop-up
- Removed the toast for `member_online` notifications (user request); the bell count is the signal.
- Header bell: realtime refresh as before; while realtime is not connected it re-checks every 3 s (tab visible), and every 30 s even when connected as a safety net; also re-checks when the tab becomes visible. When the count changes it fires `luvzy:inbox-count-changed`, so an open Notifications page reloads its list (no "Loading" flash once items are shown).
- realtime.ts: any Pusher `state_change` away from "connected" marks realtime as disconnected (previously "connecting" during retries still counted as connected, which paused the fallback).

## 2026-11-21 — Unread chat count live without reload; girl-started chats fixed
- Website: unread chat count (nav badge, bottom nav, Home "Unread Chats") re-checks every 3 s while realtime is down (was 15 s), every 30 s as a safety net when connected, and when the tab becomes visible. Chats page: the conversation list re-checks every 3 s without realtime whether or not a conversation is open; the open thread every 3 s (was 15 s). Shared constants `LIVE_FALLBACK_POLL_MS` / `LIVE_SAFETY_CHECK_MS`.
- Backend bug fix: `ChatMessagingService::open` closure used `$participant` without importing it, so a girl starting a chat with a boy got HTTP 500 ("Undefined variable $participant"). Added it to the `use (...)` list.

## 2026-11-21 — Opening Notifications marks everything read
- `NotificationsPage` calls `PATCH /notifications/read-all` when it loads with unread items (tab visible), and again for new arrivals while open; the bell drops to 0. Items unread on arrival keep the `unread` style and a "New" label for the current visit only. "Mark all read" button and click-to-read removed (clicking an "online now" item still opens her profile).
- Loop safety: each notification id is sent to read-all at most once (`marked` ref; removed again if the request fails), one page refresh at a time (`running`/`again` refs), and the page only signals the bell after it actually marked something. The bell signals an open page while anything is still unread, so a failed attempt is retried on its next check.

## 2026-11-21 — Notifications page redesign (tabs, grouping, people and actions)
- Backend: `NotificationCategories` maps types to tabs — matches (`member_online`, `profile.like`, `profile.interest`), chats (`chat.message`), calls (`call.missed`), system (everything else incl. admin campaigns with no type). `GET /notifications` accepts `category` (all|matches|chats|calls|system) and `page`; adds `meta.counts` per tab and per item `category` + `person`.
- `person` comes from `NotificationPeople` (data keys member_id / actor_id / caller_id): an Explore-shaped card (photo, online, available_actions, call rates, host plan) only when GET /home/profiles/{id} would open for the viewer (active, verified, opposite type, adult, host plan if paid host, not blocked either way); otherwise null. Rules mirror HomeController::profile (duplicated, documented in the class).
- New chat notifications: `ChatMessagingService::send` notifies the recipient ("New message from X", 120-char preview, type `chat.message`, data conversation_id + actor_id) for newly created messages only; coalesced per conversation while unread; blocks respected via MemberNotificationService. Missed-call data now includes `call_type`.
- Website: redesigned page per user mock — hero with bell art, pill tabs with counts, Mark all as read + ⋯ menu (Refresh, Notification settings), Today/Yesterday/date groups, avatar with online dot or type icon, "New" pill + dot for items unread on arrival, actions (Message/Reply/Send message → /chats/{id}; Call / Call back via the existing CallButton for boys only, like Explore; View wallet; View earnings), load more, per-tab empty states, side cards (Notification Settings → /settings, Stay in the loop). Responsive at 1180/860/560 px.
- Automatic mark-read on opening is quiet (`customerApi.readAll(true)` suppresses the server's "Notifications updated" toast); the button still shows it.
- Not built (no backing data): "You have a new match!" (mutual like) notifications.

## 2026-11-21 — Settings page redesign
- `luvzy-website` SettingsPage rebuilt to the user's mock: hero with gear tile art, left section menu (General, Notifications, Privacy & Safety, Account, Coins & Payments, Help & Support, About; `?section=` in the URL, active pill scrolled into view on phones), content card with two-column group cards (one column ≤1100 px), rows with icons, switches and chevrons.
- Only real settings change anything: Show online status (girls, with the Go online/offline confirmation; boys "always online", disabled), In-app notifications (`PATCH /notification-preferences`, admin announcements only — described as such), Sign out (useSignOut). "Visible in Explore" (always on) and "Quiet mode" ("Not available yet") are shown disabled because no backend exists. Links: blocked profiles (live count) and Safety → /safety, privacy policy, terms, community guidelines, help, wallet, earnings (girls), profile, edit, delete account. Coins section shows the live wallet balance; Notifications section lists always-delivered alert types (online alerts for boys only).
- Notifications page "Notification Settings" card and ⋯ menu now open `/settings?section=notifications`.
- Fixed invalid `font:<weight> <size>/<lh> inherit` shorthands in overrides.css (browsers drop them), which also affected the Notifications page tabs and buttons.
- 2026-11-21: Removed the two sparkle icons beside the Settings hero gear (user found them AI-looking); only the gear tile and its glow remain.

## 2026-11-21 — In-app notifications switch now stops every notification (opt-out, on by default)
- User chose "On by default": `MemberNotificationService::notify` writes nothing for members with `user_profiles.notifications_enabled = false` (messages, likes/interest, missed calls, stories, wallet, withdrawals); `GirlOnlineAlerts` skips boys with it off; admin campaigns already filtered on it.
- Migration `2026_11_21_000001_turn_on_member_notifications_by_default`: column default → true and every existing profile set to true (members can switch off again; down() restores only the default). Ran on local MySQL: 851/851 on.
- Registration: missing `notifications_enabled` now means true; the website sign-up box is ticked by default with clearer wording. Settings copy: "Receive messages, matches, calls and updates." / "Off: you will not get any notifications."; Notifications section lists what you get, shown as paused ("Off") when switched off.
- 2026-11-21: Settings: removed the Show online status and Quiet mode rows from every section (user request). Girls change their status only with the header switch (still asks to confirm). Tests updated: memberSafety presence test now uses the header switch; settings.test checks both rows are gone. Full vitest 213 passed + the 8 old failures.

## 2026-11-21 — Admin controls: in-app notifications and Visible in Explore per member
- New `users.explore_visible` (bool, default true, indexed; migration 2026_11_21_000002). When false the member is left out of Explore, Home's Active list, random-call matches and the online count, and their online alerts are not sent; saved favourites, existing chats and direct profile links still work. Exposed as `explore_visible` on /auth/me payloads (website, app, legacy).
- Admin: `PATCH /admin/users/{user}/notifications` {notifications_enabled, reason} and `PATCH /admin/users/{user}/explore-visibility` {explore_visible, reason}; `users.update` permission, reason 10–1000 chars, row lock, audit actions `users.notifications_changed` / `users.explore_visibility_changed`. Realtime: member channel ['account', …] (Settings reloads) and, for visibility, the opposite audience ['home','presence','profiles'] (Explore/Home lists reload). Admin Show page Account section: two switches with the same reason → confirm flow; `details.account.notificationsEnabled/exploreVisible`, `can.manageNotifications/manageExploreVisibility`.
- Website: Settings "Visible in Explore" shows the real state (read-only for members; hidden → "Hidden by the LUVZY team. Contact support to change this."). Without Reverb, Settings re-checks /auth/me every 3 s and Explore lists every 10 s (visible tab only).

## 2026-11-21 — Wallet (Coin Packages) page redesign
- `luvzy-website` WalletPage re-laid out to the user's mock; purchase logic (demo checkout confirm, Razorpay order/verify/poll/failure reporting) unchanged. Header (COIN STORE / Coin Packages / checkout badge), balance hero with CSS coin art (`.wallet-balance strong` still holds the number), pack cards (badge with crown for "popular" and bolt for "value", silver heart coin icon, "₹price · Includes N bonus", gradient "Buy coins →", corner ribbon on the popular card), info bar, Wallet Insights (current balance, total added, total transactions), Transaction History (first 5; "View all" expands and loads the next page, then "Load more"; credit/debit pills). Styles scoped under `.nc-wallet-page` (overrides the older `.nc-wallet-head` card), responsive at 980/720 px.
- Backend: `GET /wallet/transactions` adds `summary` {total_added, total_spent, transactions} for the whole coin wallet (not just the page).
- 2026-11-21: Matches: removing a like/interest now removes the card from the list as soon as the server confirms (no reload); a failed unlike restores the heart and keeps the card. Test in tests/explore.test.tsx (fails without the fix). Chrome: card gone in 0.2 s, same after reload.
- 2026-11-21: Notifications page full width: while it is shown, main.wrap drops its 1220 px cap and uses the header's edge spacing (22 px, 16 px ≤640, 10 px ≤360); page max-width removed; side column clamp(300px,22vw,400px). Design and behaviour unchanged. Chrome 2560→320 px: content edges match the header logo/icons, no horizontal overflow.
- 2026-11-21: Wallet page full width, same approach as Notifications (main.wrap uncapped while .nc-wallet-page is shown; header edge spacing 22/16/10 px; page max-width removed). Chrome 2560→320 px: edges match the header, packs 3 across down to ~1000 px then 2 and 1, insights 4→3→1 columns, no horizontal overflow.
- 2026-11-21: Settings page full width, same approach as Notifications/Wallet (main.wrap uncapped while .nc-settings-page is shown; header edge spacing 22/16/10 px; page max-width removed; side menu clamp(240px,17vw,300px)). Chrome 2560→320 px: edges match the header, groups 2 columns ≥1100 px then 1, menu becomes the scrolling bar ≤860 px, no horizontal overflow.
- 2026-11-21: Help & FAQ full width: '.luvzy-help .container' widened (overrides.css) to the header's edge spacing. Also corrected the full-width breakpoints for Help, Notifications, Wallet and Settings to the header's own (22 px; 16 px ≤740; 10 px ≤365) — previously 640/360, which was 6 px off between 641–740 px. Chrome: all four pages' edges equal the header logo at 1920/768/740/700/390/365/320 px, no horizontal overflow (Help's category chip row scrolls sideways by design).
- 2026-11-21: Likes ('Liked you') full width: page tagged .nc-likes-page (page + loading skeleton); main.wrap uncapped with header edge spacing (22/16/10 px at 740/365); search spans the row (single-column filters grid); card grid auto-fill minmax(260px,1fr) above 740 px (9/6/5/3/2 columns at 2560/1920/1440/1024/768), phones keep 2. Chrome checked 2560→320 px, no overflow.
- 2026-11-21: Calls full width: main.wrap:has(.nc-calls-page) side padding = header edge spacing (22/16/10 px at 740/365; existing top/bottom padding kept), .nc-calls-page 1380 px cap removed. Phones: sort control column max-content so 'Newest First' is no longer cut off. Chrome 2560→320 px: edges match the header, no overflow.
- 2026-11-21: Featured Spotlight full width: main.wrap uncapped while .spotlight-page is shown, header edge spacing (22/16/10 px at 740/365). Chrome 2560→320 px: edges match the header, no horizontal overflow.
- 2026-11-21: Safety center full width: section tagged .nc-safety-page; main.wrap uncapped with header edge spacing (22/16/10 px at 740/365). Chrome 2560→320 px: edges match the header, no overflow.

## 2026-11-21 — True matches (mutual likes), "You have a new match!", Liked you in the header
- Header (website main nav): Home · Explore · Liked you (/likes, Heart) · Matches (/matches, HeartHandshake) · Chats · Calls (+ Earnings for girls). ☰ menu order updated the same way. Fits 1024–1440 px with 7 items; ≤900 px uses the bottom bar.
- Matches page: tabs "Matches" (default; people who liked/showed interest in you AND you in them — interest counts as like, as everywhere else) and "You liked" (the old list). "See who liked you →" link; empty states per tab. Unliking still removes the card in both tabs.
- Backend: `GET /home/explore?mutual_only=1` (both directions via user_interactions like OR interests); `favorites_only` unchanged. `HomeController::notifyProfileInteraction`: if the other member already liked/showed interest, both get `profile.match` "You have a new match!" / "You and X are now a match. Start a conversation." (data.actor_id, dedupe `match:{lo}:{hi}`, coalesced while unread, blocks respected) instead of a plain "New like". `profile.match` is in the Notifications "Matches" tab; its row shows the person and "Send message".

## 2026-11-21 — My profile page redesign
- `luvzy-website` ProfilePage rebuilt to the user's mock; full width like the other pages (.nc-profile-page). Hero with glowing heart; profile card (avatar ring, online dot — boys always, girls from presence; verified badge from /home profile; "age · city · Boy/Girl profile"; Edit profile); Profile photo panel (current photo with approved tick, dashed "Upload photo" picker showing the chosen file name, Submit photo / Refresh review status, pending/rejected/success messages — upload reads the file from the input; empty submit → "Choose a photo to upload first."); About me (bio, age/city/gender facts, interests, pencil → /edit); My connections (Liked you count → /likes; Matches count = true matches via exploreProfiles mutual → /matches); Account & preferences list with coloured icons, Sign out (useSignOut) and red Delete account; trust strip (data safe, in control, instant updates, Need help → /help).
- Name and verified badge now come from the server profile (falls back to the stored name).

## 2026-11-21 — Edit profile page redesign
- `luvzy-website` EditPage rebuilt to the user's mock, full width (shares .nc-profile-page styles): hero, summary card (photo/online dot/verified/age·city·type, "Change photo" → /profile where the uploader is), labelled rows with icon + help text (Full name read-only, Date of birth, City, Profile type disabled, short introduction with live "n / 300" counter, interest chips with ticks), Save profile / Cancel, side cards "Profile completeness" (live % and checklist from the current form values: name, DOB 18+, profile type, introduction, ≥2 interests) and "Tips for a great profile", trust strip.
- Fields are now controlled; save payload and validation unchanged (DOB 18+, city ≥2, ≥2 interests; server field errors shown under each field). Intro limit 230 → 300 characters (server allows 500).

## 2026-11-21 — Readable member addresses (handles)
- Website addresses use a handle instead of the database id: profile `/u/{name-slug}-{code}`, chat `/chats/{name-slug}-{code}` (Instagram/X style). `users.public_id` is a permanent random 8-character code (alphabet without 0/1/i/l/o); only the code identifies the member, so links made before a rename still work and ids can't be enumerated.
- Migration `2026_11_21_000003_add_public_id_to_users_table` (adds and backfills; run locally). New users get a code on create; rows inserted without the model get one lazily in `User::handle()`, which never replaces a stored code.
- API: `handle` is added to profile, explore, likes, favorites, chat participant, call peer, story author and notification person payloads. `GET /home/profiles/{member}` and `POST /chat/conversations` (`participant`) accept a handle, a bare code or a numeric id; the mobile app's numeric `participant_id` keeps working.
- Website: old `/home/profile/{id}`, `/profile/{id}` and `/chats/{id}` links still open and replace the address with the handle form. `/edit`, `/profile` (own pages) have no id and are unchanged.

## 2026-11-21 — Chat offered only to members who can chat
- `User::canChat()` (active, verified, chat on, saved date of birth 18+) is the single rule. ChatMessagingService enforces it; Explore `available_actions`, Home active-profile `chat_enabled` and notification person cards use it, so a boy without a birth date (who girls can still see) gets no Message button.
- Errors name the right person: "{Name} cannot chat right now." for the other member; "Add your date of birth in Edit profile to use chat." / "Your account cannot use chat right now." for the viewer.
- Website: a chat opened from the address uses `openChatConversation(ref, quiet=true)`; the page's own "Chat unavailable" panel shows the reason, no toast. Tab title for /chats/* is "Chats", for profile addresses "Profile" (no handle code in the title).

## 2026-11-21 — Age rule: 18+ confirmation at sign-up is enough (user decision)
- User: no need to require a date of birth; the 18+ confirmation at registration (`adult_consent`, required on website and app) is enough. Registration saves no birth date.
- One rule everywhere: no saved birth date is allowed; a saved birth date under 18 is still excluded (Edit profile already refuses one). `User::meetsAgeRule()` and `UserProfile::whereAgeAllowed()`; `User::canChat()` uses it.
- Applied to: Home active profiles, Explore/Matches, Liked you, likes/interest/profile/random-call checks, community posts, chat list and chat open, random call girl pool (CallService), Spotlight (viewer, featured member, booking). Previously girls needed a saved birth date to be listed, liked, chatted or called.
- Not changed: the Edit profile form still asks for a date of birth when saving; Explore's age-range filter only matches members with a birth date.
- LikesReceivedApiTest updated: a girl without a birth date is now listed (old rule hid her).

## 2026-11-21 — Full review fixes (reviewer + security + browser)
- Age rule now applied on every path (profile open/photo/likes via isEligibleCounterpart, notification person cards, story owner can_open, calls CallService::isEligible, online alerts): all use User::meetsAgeRule().
- Home `people` / `interested_people` now require verified (+ paid host has a plan), like Explore; new phone sign-ups (girls start unverified) no longer appear before review.
- Random calls (CallService::randomCandidateQuery, also the matched-host path) skip members hidden from Explore. Online alerts skip a paid host without a plan.
- Chat open: block check first, then one neutral "This member is not available for chat right now." (no name, ids cannot be walked to collect names).
- Admin notifications switch reads a just-created profile row as on (it was read as off and the change was skipped).
- Website: ChatsPage open callbacks compare with the current address (ref), a failed open is not retried on list refreshes until the address changes; Explore/Matches loaded key includes the Matches tab so background refreshes keep cards on screen.
- Not changed (owner decision needed): online alerts have no cooldown, so a girl toggling Offline/Online repeatedly sends a new alert to every boy each time; numeric ids still resolve (mobile app) and payloads still include id.

## 2026-11-21 — Notification retention (30 days)
- Owner: keep only the last 30 days of notifications, cleaned by a monthly scheduled job. `php artisan notifications:prune --days=30` (app/Console/Commands/PruneOldNotifications.php) deletes `user_notifications` rows older than 30 days, read or unread, system or campaign, in 1000-row id-ordered batches. Scheduled in routes/console.php: 1st of every month at 03:40 (server time), withoutOverlapping.
- Campaign stats (recipient_count / delivered_count) live on the campaign tables, so they are unaffected. One-time dedupe keys (purchase, withdrawal, missed call, story comment) lose their row after 30 days; these events do not repeat, so no duplicate alerts are expected.
- Requires the server cron `* * * * * php artisan schedule:run` (Laravel scheduler).

## 2026-11-21 — Default birth date at phone sign-up (owner decision)
- Phone registration (website and mobile app, CustomerRegistrationService::registerWithVerifiedPhone) saves `date_of_birth` = 1 January of the year 18 years before the sign-up date (UserProfile::defaultSignupBirthDate; sign-up 2026-11-21 → 2008-01-01). Always 18+; the member can change it in Edit profile. The legacy email registration still requires a real date.
- Existing members without a birth date are not changed (1 locally: user 1); a backfill was offered, not run.

## 2026-11-21 — Boys' age is not displayed (owner decision)
- `User::displayAge()` returns null for boys; every member-facing payload (explore, home lists, profile, likes, favorites, chat participant, call peer, story author, notification person, spotlight, blocked list) uses it, so website and mobile app (already null-safe) show no age for boys. Admin user page still shows the real age.
- Website: boys' own My profile / Edit summary hide their age; one helper `nameWithAge` shows just the name when the age is hidden or unknown (Spotlight card, random-match card, call box), replacing "Name, 0" / "Name, 18" / "Name,"; the signed-in profile no longer falls back to a made-up age 26.
- Not changed: Explore's age-range filter for girls still filters boys by birth date.

## 2026-11-21 — Notification retention changed to 15 days, daily (owner decision)
- `notifications:prune --days=15` runs every day at 03:40 (server time); the command's default is now 15 days. Replaces the earlier 30-day monthly schedule. Girls' Explore age-range filter stays as it is (owner: keep).

## 2026-11-21 — Online members page (/online)
- New website page `/online` ("Online now"), not in the header: Home's Active section has a "View all online" link (boys and girls). It reuses the Explore page (cards, search, More Filters, infinite scroll 24 at a time, realtime/poll refresh) with `GET /home/explore?online_only=1`.
- `online_only`: for boys it lists girls whose presence is Online; boys have no Online/Offline switch and always count as online, so for girls it is all boys (same as Explore).
- Home's Active carousel now asks `GET /home/active-profiles?limit=20`; `online_count` stays the full total. Without `limit` (mobile app) the endpoint returns everyone as before. Before this, a girl's Home loaded every boy (751 locally) in one request.

## 2026-11-21 — Liked you page updates live
- Cause: the server already refreshes the liked member (BroadcastMemberPageUpdates sends to the route `target` / profile key owner with 'likes'), but with realtime (Reverb) down the /likes page and Home's Liked you section never re-checked.
- Fix (website only): while realtime is disconnected and the tab is visible, /likes checks page 1 every 3 s and reloads the list only when the total or first-page members changed (so a member who scrolled down is not reset); Home's Liked you section re-checks every 3 s. With Reverb running, updates arrive instantly as before.
- A server-side extra broadcast was tried and removed (it duplicated the middleware's). LikesRealtimeTest guards exactly one refresh to the target, including when notifications are off.

## 2026-11-21 — Chat ticks (sent / delivered / read) and instant unread drop
- New column `chat_messages.delivered_at` (migration 2026_11_21_000004, index recipient_id+delivered_at; backfilled from read_at; run locally). One grey tick = sent; two grey = delivered; two blue = read.
- Delivered = the recipient's website or app fetched chat data: `ChatMessagingService::markDelivered` runs on unread-count (checked by every signed-in page), conversation list, conversation details and messages; each sender whose messages changed gets a realtime 'chat' refresh. Reading also marks delivered. Message payload adds `delivered_at`; conversation payload adds `delivered_through_id`.
- Website: `MessageTicks` in the thread and the conversation-list preview; open-chat ticks follow delivered_through_id/read_through_id on every refresh. Opening a chat with unread messages sets its badge to 0, lowers the header count at once (`luvzy:chat-read` event) and saves the read immediately from the newest incoming message, without waiting for the thread to load.
- Note: delivery shows when the other member has the site/app open (any page); with Reverb down the sender sees it within the 3 s fallback check.

## 2026-11-21 — One revenue split for chat, audio and video (owner: girls 30%, company the rest)
- New `App\Services\Wallet\RevenueShareCalculator` (+ `RevenueSplit`) is the only revenue arithmetic: price from the girl's plan (`price(plan, chat|audio|video)`), revenue = coins × coin value, host share = plan commission (30.00 on all plans) rounded half-up to the paisa, company = revenue − host share. Integer-only with overflow guards.
- Used by: chat pack purchase (ChatMessagingService), call pricing and coin-value snapshot (CallService), per-minute call earnings (CallBillingService), HostEarningsCreditService (now only credits), and the admin Coin economy preview/price equivalents (RevenueCalculationService).
- Coin value: the saved Admin → Coin economy value; when none is saved, the same INR 0.200000 the page shows (`DEFAULT_INR_PER_COIN`, = 100 coins for INR 20). Before this, an unsaved value meant hosts earned INR 0 while boys were still charged. A saved value that cannot be read throws (paid services refused, nothing charged) instead of guessing; the settings form now only accepts plain decimals (no ".5", "+0.5", "00.50").
- Admin preview now reports host share = actual payout (30% of the full value) and adds `company_share_minor`; gateway/tax/Agora costs come out of the company share (previously the preview took 30% of net after costs, which disagreed with real credits).
- Restored `database/seeders/CoinRevenueSettingsSeeder.php` (from a T3 checkpoint; it had been deleted and ~145 tests depended on it).
- Unchanged, owner to decide: non-paid hosts — calls with them are free, chat packs are still charged but the girl earns nothing (only paid hosts can see/withdraw earnings); and what "Conversion active = off" should mean (today the default INR 0.20 then applies).

## 2026-11-21 — Every girl earns; girls get Host plans instead of coin packages (owner decision)
- Owner chose "every girl earns": a girl gets the admin's default plan (`is_default`, else first active, never a deleted one) at sign-up and `is_paid_host = true`; `host_plan_selected_at` stays null so the default is not her choice (she may pick another plan at once; the 7-day wait applies between her own changes). If no active plan exists she stays a regular member until one does. The admin "Paid host" switch still turns earning off for one member.
- Migration 2026_11_21_000005 (run locally): default plan for girls without one (with history row), `is_paid_host` on for girls with a plan except those whose latest admin edit switched it off, and the sign-up assignment (single row, selected within 10 min of account creation) no longer counts as a choice. Data-only, no down().
- Consequence: calls with every girl are now charged at her plan's rates and she earns 30%.
- HostCallPlanSelectionService: no wait when her current plan was deactivated/deleted.
- Plans API adds is_default, commission_percentage, earnings_paise per chat pack / audio minute / video minute (RevenueShareCalculator), change_interval_days, next_change_at.
- Website: girls' /wallet → /host-plans (HostPlansPage: current plan, each plan's prices and her earnings, confirm before switching, next change date, "earning not active" state on 403); boys keep CoinPackagesPage. Menu, My profile and Settings show "Host plans" for girls.
- Open (owner): girls can no longer reach coin packs but Spotlight is paid in coins; refunds/chargebacks do not reverse host earnings; coin packages priced below the host share per coin would let self-dealing pay out more than paid.

## 2026-11-21 — Strict money security pass (chat coins and earnings)
- Reviews: security (Claude), second opinion (Codex), tester (25 adversarial chat-money tests in ChatMoneySecurityTest), judge. Confirmed: every price, deduction and earning is server-side; client sends only ids/keys; money fields rejected; no IDOR; idempotent; ledger always paired.
- Fixed:
  - Refund/chargeback fraud: EarningsHoldService. Hosts paid with a buyer's coins since a purchase are put on an earnings hold when it is refunded after the coins were spent, or charged back; withdrawals cannot be requested or approved while held; admin hold/release PATCH /admin/users/{id}/earnings-hold (withdrawals.approve, reason, audit). On a chargeback the buyer's coin spending pauses (users.coin_spending_paused_at; chat packs, Spotlight, call start and per-minute billing); purchases/refunds/admin corrections still work; a won dispute resumes it; admin pause/resume PATCH /admin/users/{id}/coin-spending (wallets.adjust). Migrations 000006 and 000007 (run locally).
  - Separation of duties: an admin who manually credited a host's earnings in the last 90 days cannot approve her withdrawal.
  - Demo coin checkout only in local/testing environments whatever COIN_PURCHASES_DUMMY_ENABLED says.
  - Chat pack price confirmation: optional expected_coins; mismatch → 409, server price always charged; website sends the price shown.
  - Per-route throttle names (chat-open/send/extension, host plan, withdrawals, payout, profile photo, Spotlight) so sending messages cannot block a pack purchase.
  - HostPayoutAccount verification fields no longer mass-assignable; plan change interval minimum 1 day.
  - Website: real type check is `npx tsc -b --noEmit` (root tsconfig has no files; `tsc -p .` checks nothing — earlier "tsc clean" notes in this file were not valid). Fixed WalletSummary duplicate (now WalletInsightsSummary) and a story-viewer narrowing error.
- Open for the owner: automatic reversal of earnings (we hold instead); hold release and approval can be the same admin; withdrawals approved before a hold are not recalled; no admin action yet to verify payout accounts (so no withdrawals possible); Spotlight coins for girls; minimum coin-package price vs host share; 429s under bursty chat without Reverb.

## 2026-11-22 — Help desk chat
- One help desk conversation per member (`support_conversations.user_id` unique), plain-text messages (`support_messages`, sender `member`|`admin`, `read_at` = read by the other side). Member API has no conversation id (`/api/v1/support/conversation|messages|read`), so a member can only reach their own chat.
- Team replies show to members as "LUVZY Support"; the admin's name stays in the admin UI only.
- New admin permission `support.manage` (Super Admin, Customer Support) for `/admin/support` (list, chat, reply, resolve/reopen). Replies and status changes are audited without the message text.
- Flood limits: 10 member messages in a row without a team reply, plus 10 sends/minute. A member message reopens a resolved chat.
- A reply writes a `support.reply` notification (deduplicated while unread); reading the chat also marks that notification read, so the next reply notifies again.
- Early plan change: girls can still tap other plans; the site explains the date and links to `/help?chat=host-plan` (pre-filled message). The server error now gives the date in IST and mentions the help desk. Admins change a girl's plan early from her user edit page.
- The Help page's preview-only "support request" form (it never sent anything) was replaced by the chat; the bottom "Chat with support" button opens it.

## 2026-11-22 — Contact us replaces the Help page chat
- /contact-us (signed-in members): form with Subject (3–120, one line) and Message (10–2000), both required; the same rules on the server (FormRequest + SupportChatService after cleaning). Each submission is a contact request (`support_conversations.subject`, several per member, at most 5 open; replying on a resolved one counts against that cap) with its own chat thread.
- Prefill only from router state set by Host Plans (`{contact:{topic:'host-plan', currentPlan, requestedPlan, nextChangeAt}}`); a direct visit or reload after sending shows empty fields. Links cannot inject text.
- Admin module "Contact Requests" (`/admin/contact-requests`, permission `support.manage`): list with user name linking to `/admin/users/{id}` (when the admin has `users.view`), subject, status; detail with thread, reply, resolve/reopen, and a Host plan panel.
- Host plan tools need `users.update`: `PATCH /admin/users/{user}/host-plan` (active plan, girl with paid hosting; counts as a change, so a new wait starts; snapshot + audit + notification) and `PATCH /admin/users/{user}/host-plan-wait` (sets `users.host_plan_wait_reset_at`; the wait is lifted while reset_at >= selected_at; any later change clears the reset). Both require a reason (audit).
- Instant admin updates: private channel `Admin.ContactRequests` (admin guard, `support.manage`) via new `POST /admin/broadcasting/auth`, which accepts only `private-Admin.*` channels; member channels now require a member (`instanceof User`). Fallback polling 5 s on admin pages and on /contact-us while Reverb is down; no refresh or mark-read while the tab is hidden.

## 2026-11-24 — Centralized localization (plan: docs/ai/localization-plan.md)
- Backend is the single source of truth. English catalogue files `resources/i18n/catalogue/en/**/*.json` (key → value, clients web/app/server) are synced into the DB; all catalogue files together form one catalogue (group = first key segment; duplicate keys across files fail a test). Translation migrators may add keys in `catalogue/en/_staging/<package>.json`.
- Workflow draft → in_review → approved → publish; each publish = immutable per-language version (JSON per group); rollback = new version. Publish blocked on missing/invalid/stale-sensitive values. Clients get only published text; a group not published in a language is served in English.
- Codes (BCP-47): en ml hi ta kn te bn mr gu pa-Guru or as ur kok sa ne sd-Arab mai doi ks-Arab mni-Beng brx sat-Olck (scripts follow the native names given by the owner). RTL: ur, sd-Arab, ks-Arab. Shared plural-rule table (CLDR; sa/mai/mni → other only) used by backend, web and app.
- Only English active and published at seed; other 22 languages seeded inactive with AI-drafted translations in draft status (origin ai_draft) — never published by seeders; admin activates after native/legal review and publish. Activation requires a published version.
- Locale resolution: valid active `X-Luvzy-Locale` header (or `?locale=` on public GETs) → user's saved preference → en. Accept-Language ignored. Admin panel stays English.
- Defaults chosen (flag to owner): English text is legally binding (translated legal pages show a notice + link to English); OTP SMS stays English (DLT templates per language) behind `localization.localized_sms=false`; new permissions granted to Super Admin only; Latin digits + en-IN grouping for all money/coins/OTP; admin-written content (campaigns, plan/package names) not translated; no locale URLs; the same admin may edit and approve (separate permissions, flag separation of duties); app registration `preferred_locale` optional for older builds.
- Host Terms: legal documents become structure files + catalogue keys; rendered English host-terms section must hash to config('legal.host_terms.sha256'); a publish/sync/rollback that changes it is blocked; acceptance records locale + translation_version.

## 2026-11-24T20:02:59+00:00 — Delegation provider authorization
User authorized Claude team for remaining implementation and independent reviews after Codex delegation became unavailable. Continue without repeated provider confirmation.

## 2026-12-08 — Per-recipient presence patch on `member.page.updated`
- Apps with paged listings need to know which loaded rows went online/offline. Today's resource hints stay exactly as they are (shared `App.Members.{role}` channel and the member's own channel), so old apps and the website are unaffected.
- New event `MemberPresencePatched` (same wire name `member.page.updated`, payload `{resources: [], members: [{id, online}]}`) goes only to each eligible recipient's private `App.Models.User.{id}` channel. The shared channel is not used for it because it also reaches members who blocked the girl, or whom she blocked.
- Recipients: active opposite-role members seen within 24 hours who are not blocked either way. Sent only when the member is listable to the opposite role (same predicate as Explore/Online now plus usable city and current Host Terms for girls), so a hidden, unverified or locked member leaks nothing.
- Triggers: member presence PATCH (girls), admin presence change, missed-call auto-offline. Delivered by a queued, unique-until-processing job in chunks of 100 channels. Cost scales with recently active opposite-role members; the 24-hour window is the bound.

## 2026-12-10 — Incoming calls via FCM and native Android ringing
- Owner provided Firebase project `luvzy-d69f6` (Android app `com.luvzy.luvzy_app`) and an FCM service-account key kept outside the repos; the backend reads it through `FIREBASE_CREDENTIALS` (path only). Sending is off unless `FCM_ENABLED=true`.
- Girls' devices register with `POST /api/mobile/v1/devices` (Firebase Installation ID, or a classic token on old Play Services). Rows cascade from the Sanctum token, so logout, forced logout and account deletion remove them; one row per token, at most 5 per member; expired tokens are skipped.
- A `CallSession` observer queues `SendCallPush` on the `push` queue after commit: a HIGH-priority data message `call.incoming` {call_id, call_type, caller_name, ring_seconds, ring_expires_at_ms (string epoch ms, server expiry; ring_seconds kept for older apps), decline_url} when a call starts ringing, and a HIGH-priority `call.cancel` (TTL 60 s, collapse key `call-{id}`; was NORMAL until 2026-12-20, so Doze could delay it while the phone still rang) when it leaves ringing. A dedicated worker must listen to `push`.
- Android: a native FirebaseMessagingService posts a CallStyle notification with a full-screen intent and an insistent ringtone (works with the app killed); Answer opens the app into the existing accept flow; Decline posts a short-lived signed URL from native code (owner-approved exception to "all HTTP through DioApiClient"); the ring ends on answer, decline, cancel push, the ring deadline or app dismiss. No MANAGE_OWN_CALLS, no phoneCall foreground service, no Telecom, no battery-optimization exemption. minSdk raised to 24 (owner decision).
- Lock-screen privacy: notification is VISIBILITY_PRIVATE with a nameless public version; the app shows over the keyguard only while launched for a call.
- Play release needs the USE_FULL_SCREEN_INTENT declaration (calling) in Play Console and Data safety / privacy policy updates for device push IDs; the production application ID must be registered in Firebase before release.


## Callee push reachability window (owner, 2026-12-11)

- A girl whose Online switch is on stays callable for up to 24 hours after her last app activity when a push device sits on a live login (`CALL_CALLEE_PUSH_WINDOW_HOURS`, default 24). The owner chose to keep 24 hours: more calls reach her with the app closed; a dead or forgotten phone is switched offline by the 3-missed-calls rule.

## OTP per-IP daily cap (owner, 2026-12-11)

- `OTP_REQUESTER_ALL_NUMBERS_DAILY_LIMIT` (codes per 24 h for one IP or IPv6 /64 across all numbers) defaults to 500 so users behind a shared carrier IP (CGNAT) are not blocked; the owner may tune it later.

## Account lock pages: Deactivated and Unverified (owner, 2026-12-11)

- Deactivation (status not active) and admin removal of verification still sign the member out of every device at once (MemberSessionTerminator, `member.session.ended`, no toast). The new pages appear when the member signs in again.
- Phone OTP sign-in (website and app) now succeeds for a non-active member (self-closed `suspended` included) into a LOCK SESSION: website session key `member_lock_session`, app token named `luvzy-mobile-locked`, both written server-side by `MemberAccountLock`. Legacy email/password login and phone-link still refuse non-active accounts.
- `EnsureActiveMember`: a lock session passes only the support chat, `auth/me`, `auth/logout` and `broadcasting/auth`; every other route answers 403 `account_deactivated`. Any other session of a non-active member (predates the deactivation, actingAs, old token) keeps the 401 `account_inactive`, revoke and call end. Her own photo is not allowlisted: `HomeController::profilePhoto` refuses a non-active viewer anyway.
- Unverified: `User::verificationRemovedByAdmin()` = not verified AND an `admin_audit_logs` row `users.verification_changed` for the user (the admin toggle is the only writer of `is_verified` after registration). Boys and girls. A new girl has no such row and keeps the waiting page (`verification_pending`). Locked routes answer 403 `account_unverified` with the existing `EnsureVerifiedMember` allowlist (support, deletion, Host Terms acceptance, me/logout, own photo). No migration; a stored column can replace the predicate later.
- Precedence: deactivated, unverified, pending, host terms. `account_lock` (`null|deactivated|unverified`) is added to every `user` payload (sign-in, registration, `auth/me`).
- Realtime: re-activation (`UserStatusService`) sends `member.page.updated ['account']` on the member's own channel (verification toggle already did). The `App.Members.{role}` channel additionally requires an active, not-unverified member; the own channel stays open to locked members.

## 2026-12-13 — Story admin approval (supersedes "Instant story publishing", 2026-11-20)

- **D1 Mandatory approval.** Every new story is `pending` and invisible to other members until an admin approves it. No toggle; `story_settings.media_review_required` stays profile-photo only.
- **Countdown.** `expires_at = approval time + expiration_days`; upload sets `approved_at`, `published_at`, `expires_at` to null. Rejected stories are never public. Approval is refused when the media file is missing.
- **D2 Stale pending.** Pending longer than `STORIES_PENDING_MAX_AGE_DAYS` (default 7, 0 = never) is auto-rejected by the hourly prune with reason "Not reviewed within N days"; the owner gets an in-app notice.
- **D3 Rejected retention.** Rejected stories are purged (row, media, history) `STORIES_REJECTED_RETENTION_DAYS` (default 30, 0 = keep) after rejection via `StoryPurger`; the admin audit log row stays.
- **D4 Reason shown.** The admin's rejection reason is shown to the owner (in-app notice and own story on website/app); API field `rejection_reason`, owner only.
- **D5 No backfill.** Stories already live from instant publishing run to their own expiry.
- **Realtime.** The upload hint goes to the owner only; approval sends the audience refresh. Admin sidebar shows a pending-stories badge.
- **Review follow-ups (2026-12-13).** An approval needs no typed reason (reject and remove still do). The system auto-reject writes a `stories.auto_rejected` admin audit row (no admin) that outlives the purge. The rejected purge also removes stories an admin hid. The owner sees a rejection reason only when the story was rejected on or after `stories.rejection_reason_visible_from` (env `STORIES_REJECTION_REASON_VISIBLE_FROM`, default 2026-12-13 00:00 UTC), because earlier reasons were internal notes. The inbox notice shortens a long reason; the full text stays on the story. Home orders stories by `published_at`.


## 2026-12-14 — In-call gift catalog (supersedes "Gift maximum (send and request)", 2026-12-11)

- **Decision (owner):** gifts are picked from one shared catalog (`gifts` table, admin "Gift management"), priced in coins only. There is no custom amount anywhere. The girl asks for a specific gift; the boy sends exactly that gift or declines; the boy can also send any catalog gift himself.
- **Removed rules:** the 50-coin minimum, the manual maximum (`gifts.manual_max_coins`), the quick-pick packages and the 100000 request cap. `GiftAmountPolicy` and `call_gifts.{min_coins,manual_max_coins,packages,request_max_coins}` are deleted. Old `gifts.manual_max_coins` revision rows stay as history, are never read and are hidden from the admin history. Kept: the 100-coin reserve, the daily caps (floor now 1 coin), the request TTL (60 s) and cooldown (20 s), earnings hold, host share = host plan %, ledger rows, call totals, talk time following the balance.
- **v1 contract exception (no version bump):** `POST /calls/{call}/gifts` and `/gift-requests` take `gift_id` (send also an optional `expected_coins`); accept takes only `idempotency_key`. Any `coins` key is `422` with "Gifts are now picked from the gift list. Please update LUVZY to send or ask for gifts." Old app builds therefore cannot send, ask for or accept gifts until updated (released builds send `coins` on accept too, so their accept is refused with the same 422). Reason: a priced catalog cannot honour an arbitrary coin amount, and the app is the only client. Contract: `docs/payments-and-calls-api.md` "In-call gifts".
- **Snapshots:** `call_gifts` and `call_gift_requests` freeze `gift_id`, `gift_name`, `gift_image_path` and `coins`. Accepting a request charges the request's snapshot (price edits or deactivation during the 60 s TTL change nothing). A direct send charges the catalog price at send time; `expected_coins` only guards against surprises (`409 gift_price_changed`), it is never charged. No backfill: older rows show "Coins gift" with no image.
- **Locking:** participants -> call -> gift requests -> gift row (shared lock) -> caller wallet -> host earnings. Admin writes lock only the gift row (`FOR UPDATE`), so an edit waits for a running send and a send waits for an edit. Opt-in MySQL test: `FinancialMySqlGiftConcurrencyTest`.
- **Catalog rules:** coin price integer 1..100000; code is create-only (`^[a-z0-9-]{2,80}$`, unique); a gift in call history is deactivated instead of deleted (FK `restrictOnDelete`); images mirror coin package images (`public` disk, `gifts/{id}/{uuid}.ext`, re-encoded by `CoinPackageImage::encode`), and a file still referenced by a call gift or request snapshot is never deleted. Permissions reuse `gifts.view` (read) and `gifts.settings.manage` (write; display name now "Manage gift catalog and daily caps").
- **Seed:** `GiftCatalogSeeder` (non-overwriting by code, no images): Rose 5, Bouquet 10, Heart 15, Jewel box 20, Kiss 25, Perfume 30, Bag 35, Glass box 40, Heels 45, Chocolate box 50, Watch 55, Cake 60, Teddy bear 70, Ring 100, Necklace 250, Crown 500.
- **Deploy:** back up, deploy, `php artisan migrate`, `php artisan db:seed --class=GiftCatalogSeeder`, build admin assets (`npm run build`), upload gift images in the admin, release the app.

## 2026-12-19 — Daily gift coin caps removed (supersedes the daily caps kept on 2026-12-14)

- **Decision (owner):** the per-boy (2000 coins a day) and per-pair (1000 coins a day) gift caps are deleted. The only gift limit is the number of gifts per call (`gifts.per_call_max_count`, default 50, admin 1..500, stored on `call_sessions.gift_count`). The 100-coin reserve and the spending pause stay. See `docs/ai/latest-audit/owner-decisions.md` row GIFT-CAPS.
- **Code:** `GiftDailyCapService` and `GiftDailyAllowance` are replaced by `GiftCallLimitService` (`perCallLimit()` only). `gift_options` no longer has `daily_remaining`, `pair_remaining` or `resets_at`; `limit` is `paused`, `call_cap` or `balance`. The `422 gift_daily_cap_reached` error is gone. A gift price is no longer tied to the pair cap (catalog price stays 1..100000).
- **Data:** old `gifts.daily_cap_per_sender_coins` and `gifts.daily_cap_per_pair_coins` revision rows stay as history, are never read and are hidden from the admin history. Permission `gifts.settings.manage` is renamed "Manage gift catalog and gift limits" (migration `2026_12_19_000003`).
- **Risk accepted by the owner:** without daily caps, gift spend per day is bounded only by the wallet balance, 50 gifts per call and the catalog price. Payout controls (earnings hold, admin-approved withdrawals, refund/chargeback holds) still apply.

## 2026-12-23 — Every referral reward needs admin approval before any coin is credited

- **Decision (owner):** an eligible referral never auto-credits the 500 coins. Every reward is created `pending_review` with `hold_reasons` starting with `admin_approval_required` (cap, pause, inactive-referrer, strong-risk and Play-limit reasons are added after it). An admin approves (the only credit, ledger key `referral-reward:{id}`, once) or rejects (stored as `voided`, final, no money). Razorpay and Google Play purchases are treated the same. The friend's purchase is never blocked or delayed.
- **Caps are warnings only at approval.** `ReferralRewardService::capUsage()` returns the month and lifetime counts (credited or reversed rewards, same counting as the cap holds). The admin dialog warns when approving reaches or exceeds a cap; approval is never blocked by a cap or a risk flag. Approval is still refused when the friend no longer reaches the threshold (`no_longer_qualifies`): the detail page shows a banner and the admin rejects instead.
- **Rejection text:** the member sees a generic "Not approved. Contact support if you have questions."; the admin note is internal. No DB change: status `voided`, route `/rewards/{id}/void` and API status `not_eligible` stay (old app builds). Only labels changed ("Reject reward", "Rejected", "Not approved").
- **Notifications (automatic types, category coins, transactional, link `/referrals`):** `referral_reward_pending`, `referral_reward_approved`, `referral_reward_rejected` (inbox types `referral.reward_*`), sent by `ReferralRewardNotifier` through `DB::afterCommit` registered in `createReward`, `approve` and `void`, never inside the money transaction. Dedupe key `referral-reward:{id}:{pending|approved|rejected}`. Push text is generic (no amount, name or reason). Templates 42 to 45 (automatic 8 to 11). Rewards already pending at deploy get no notification. No reversal notification (out of scope).
- **Admin audit:** approve and reject rows carry `referral_id`, `referrer_user_id`, `hold_reasons`, `play_qualified`, `qualifying_minor` (before and after) plus `credit_ledger_entry_id` and `credited_at` (approve) or `voided_at` (reject). A refused attempt writes an audit row with `result = failed` and `after = {refused: code}`.
- **Also fixed:** `referrals:reconcile` now sweeps Google Play INR purchases as well as Razorpay. Terms of Service Referral Policy paragraph updated (host-terms section and `config/legal.php` hashes untouched; the website repo needs the same paragraph and `tests/Fixtures/legal/terms-of-service.original.json` mirrors it).
- **Deploy:** `php artisan db:seed --class=NotificationTemplateSeeder --force` (additive, keeps admin edits), then `php artisan queue:restart`. No migration.
