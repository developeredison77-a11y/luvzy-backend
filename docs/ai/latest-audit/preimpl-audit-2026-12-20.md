# LUVZY pre-implementation audit — 2026-12-20

Scope: issues A–I found during device testing (battery, home promos, Today Activity, story settings, call history, referral, incoming calls, Android back, APITxT delivery reports).
Mode: audit only. No source, schema, configuration or dependency was changed. No tests, migrations or database queries were run. Read-only `adb` was used on the M05 test phone.
Method: seven independent read-only investigations (Opus-class agents) over luvzy-backend, luvzy-app and luvzy-website, plus a Google Play policy research pass using official Google pages. Findings below cite the code they rest on. "Verified" means read in source or seen on the device. "Assumption" or "needs device test" means not proven.

Baseline: backend f4bf5d7, website 018b881 and app f2d11e5 (local, not pushed), plus the uncommitted work recorded in `owner-decisions.md` (SEC-M-01, SEC-M-06, GIFT-CAPS, MOB-07, A3).

Test device facts (verified with adb on 2026-12-20): Samsung SM-M055F, Android 16 (SDK 36). The installed app is a debuggable profile build with targetSdk 36. POST_NOTIFICATIONS is granted. The `USE_FULL_SCREEN_INTENT` app-op shows a recent `rejectTime` (see G). The app is not on the Doze allowlist; standby bucket 20.

---

## Part 1 — Executive summary

**Overall assessment.** None of the nine issues adds a new security vulnerability that an outside attacker can exploit. Server-side access control holds everywhere we looked:
- Stories enforce the admin switch on every endpoint.
- Call-history hide is participant-checked, and money rows are never touched.
- The APITxT webhook is token-protected and idempotent.

The issues are reliability, battery and UX defects, plus two product proposals with policy weight: home promos (B) and referral (F).

**Root causes found:**
- **A Battery:** for girls, the app polls `GET /calls/incoming` every 3 s while open, even when the realtime socket is live. That is about 1,200 HTTPS requests an hour, which keeps the radio awake. Separately, every girl's presence change makes every boy's Home, Explore and Call-history screens reload. No background service, wake lock, alarm or job is involved.
- **D Story settings:** the backend is correct. Flutter Home only learns of the change from a queued realtime hint. It never re-reads the setting on resume or tab reselect.
- **G Incoming calls:** a girl can be "online" with no device able to ring her (website-only online, no device, or notifications denied). The call-push is also gated by the marketing notification switches. A native/Dart foreground mismatch can ring without a screen. There is no battery-restriction guidance.
- **H Android back:** the app targets SDK 36, so Android 16 uses predictive back by default. Flutter tells the OS "framework does not handle back" on Home, on tabs, on pages opened with `context.go`, and while ringing. The OS then closes the app before the existing (correct) `AppBackHandler` runs. The M05 is Android 16, so it is affected.
- **I APITxT:** the delivery webhook is already built and tested. It is not configured: `APITXT_WEBHOOK_TOKEN` is empty, and the callback URL is not registered with APITxT.

**New deployment risks:**
1. H makes the app exit unexpectedly for every Android 16 user. This is a quality and review risk, not a policy violation.
2. G means girls miss calls, and missed calls lose revenue.
3. B and F carry policy risk:
   - showing coin prices in an Android build that cannot sell coins;
   - "estimated earnings" copy that conflicts with owner decision A2;
   - referral rewards in a model already flagged for the compensated-dating concern.

**Critical blockers:** no new Critical blocker comes from issues A–I. The existing Play blockers still stand (Part 8).

**Is the existing Play Store readiness assessment still valid?** Yes. The 2026-12-17/18 verdict of **NOT READY FOR SUBMISSION** stands. Nothing found here reverses a fix from that round. The new findings add work items. They do not change the policy analysis in `google-play-compliance.md`. Two notes:
- The target API requirement is met: app `targetSdk = 36`. Play requires API 36 for new apps and updates since 2026-08-31, and the extension ended 2026-11-01.
- H is a direct consequence of targeting 36.

---

## Part 2 — Issue-by-issue risk matrix

| Issue | Security risk | Play Store risk | Performance risk | Functional risk | Priority |
|---|---|---|---|---|---|
| A Battery consumption | None identified | Low (FGS/FSI declarations already known) | High | Medium | High |
| B Home promos (boys packages / girls earnings) | Low | High (until owner decisions; see Part 4) | Low | Medium | Medium (blocked on owner decisions) |
| C Remove Today Activity | None identified | None identified | Low (removes one duplicate request) | Low | Low |
| D Story settings sync | None identified (server enforces) | None identified | Low | Medium | Medium |
| E Call history deletion (clear-all) | Low | None identified | Low | Medium | Medium |
| F Referral system | High (reward farming, if built now) | Medium–High (policy text not found; amplifies A2) | Low | High | Defer: prerequisites first |
| G Incoming call reliability | Low | Medium (FSI and FGS declarations; battery-permission use) | Medium | High | High (Critical for revenue) |
| H Android back navigation | None identified | Low–Medium (quality/UX, not policy) | None identified | High (Android 16) | High |
| I APITxT delivery webhook | Low | None identified | Low | Medium (OTP validity wording) | Medium |

---

## Part 3 — Root cause investigation

### A. Battery consumption

**Implementation found**
- The incoming-call bloc polls every 3 s while a girl has the app open: `luvzy-app/lib/modules/calls/incoming/presentation/bloc/incoming_call_bloc.dart:35` (`pollInterval`) and `:242-246` (`Timer.periodic` to `GET /calls/incoming`). This duplicates two faster channels that already exist:
  - the realtime hint to the callee (`luvzy-backend/app/Services/Calls/CallService.php:113-116`), listened to at `incoming_call_bloc.dart:102`;
  - the native FCM HIGH-priority push (`android/.../LuvzyMessagingService.kt:38-51`).

  Expiry is handled server-side by `calls:sweep` every minute (`routes/console.php:20`).
- Shared-channel fan-out: `luvzy-backend/app/Http/Middleware/BroadcastMemberPageUpdates.php:115,144-157` sends `['presence','explore','calls','home']` to the shared boys channel on any girl's presence, profile or plan change. Every open boy app then reloads:
  - Home: 3 requests (`home_bloc.dart:154-158`).
  - Explore: first page reloaded (`explore_bloc.dart:328-351`), although the presence payload is already patched in place at `:357`.
  - Call history: `call_repository_impl.dart:178` uses `changesOf({calls})` without `ownChannelOnly`.
  - The batching window is 300 ms (`realtime_hub.dart:24`).
- The realtime socket follows the login session, not the app lifecycle (`reverb_client.dart:113-118,271-279`; `injection_container.dart:107,117`). It pings every 30 s in the background (`config/reverb.php:95`) and reloads on every hint.
- Other polls:
  - The chat thread polls every 4 s, even with the socket live (`thread_bloc.dart:26,153`).
  - The account-locked and verification-pending screens poll every 15 s with no lifecycle pause (`account_locked_bloc.dart:31,44`, `verification_pending_bloc.dart:31,44`).
  - Every reconnect triggers reloads in all listeners (`realtime_hub.dart:83-93`).

**Ruled out (verified)**
- No app wake locks. The only WAKE_LOCKs in `dumpsys power` were Agora AudioIn/AudioMix during calls.
- No alarms, jobs or running services (`dumpsys alarm`, `jobscheduler`, `activity services`).
- The call foreground service is `START_NOT_STICKY`, stops itself when the app is swiped away (`CallForegroundService.kt:78-88`), and is stopped in `ActiveCallBloc.close()`.
- The Agora engine is created only for a call and released with `stopPreview` (`agora_rtc_engine_gateway.dart:196-210,474-497`; `active_call_bloc.dart:2401`).
- No Dart FCM isolate: the `firebase_messaging` plugin is not used; there is one native service.
- No location or sensors. Shimmer and story timers stop off-screen or in the background.

**Device evidence (M05, profile build)**
- `dumpsys batterystats --charged` over 4h56m on battery: LUVZY used 40.1 mAh. Screen accounts for 34.7 mAh, CPU 5.43, and screen-off CPU about 0.006.
- Wi-Fi: 1.60 MB down and 0.68 MB up.
- There was no background drain in that window. The account role and screen time during the window are unknown, so the poll cost is **not yet measured**.

**Root cause (verified in code; size needs measurement):** constant network chatter while the app is open. The 3 s poll matters most for girls; the fan-out reloads matter most for boys as the number of online girls grows.

**Android permission and foreground-service inventory**

| Permission | Declared | Used | Play Console declaration |
|---|---|---|---|
| FOREGROUND_SERVICE + _MICROPHONE + _CAMERA | yes (`foregroundServiceType="microphone\|camera"`) | yes, during calls only | **Yes**: FGS declaration with demo video |
| FGS phoneCall / dataSync | no | no | n/a (microphone/camera is correct without Telecom) |
| USE_FULL_SCREEN_INTENT | yes | yes (`IncomingCallRinger.kt:161`, checked in `IncomingCallChannel.kt:95,119`) | **Yes**: FSI core-functionality declaration |
| WAKE_LOCK | merged from FCM/Agora | not by app code | no |
| REQUEST_IGNORE_BATTERY_OPTIMIZATIONS | no | no | n/a |
| SCHEDULE_EXACT_ALARM / USE_EXACT_ALARM | no | `setExactAndAllowWhileIdle` on API < 26 only | no |
| RECEIVE_BOOT_COMPLETED | no | no | n/a |
| READ_BASIC_PHONE_STATE, ACCESS_WIFI_STATE, BLUETOOTH_CONNECT | merged (Agora) | Agora | Data safety only |
| NFC | **present in the installed profile APK** | unknown | **Open item:** confirm the source with a release `processReleaseManifest` before submission |

### B. Home promotions

**Implementation found**
- App greeting and hero:
  - girl and fallback view: `luvzy-app/lib/modules/home/home/presentation/widgets/home_hero.dart:58-111`;
  - boy view: `widgets/boy/boy_home_welcome.dart:18-84`;
  - wired in `pages/home_page.dart:189-202` (boy) and `:295-308` (girl).
- The same block also holds **Start Random Call** and **Explore People**. Girls have no other random-call entry point (boys have `BoyHomeRandomCard`).
- Website: `luvzy-website/src/app/App.tsx:2464-2474` (`HomeCallHero`, including the hero image).
- Coin packages: `GET /wallet/packages` (`routes/api/member.php:135`, `WalletController::packages` `:71-75`, payload from `CoinPurchaseService::packagePayload` `:830-845`).
  - There is **one price per package**, with no Play-specific price.
  - The welcome pack is hidden after the first purchase.
  - Purchasability comes from `GET /wallet` `payments.enabled` (`WalletController.php:234-245`).
  - The Android wallet already shows disabled packs with "Coin purchases are not available in the app yet."
- Girls' plan: `GET /host/plans/current` (`HostCallPlanController.php:33-38,68-90`) returns server-computed `earnings_paise.{video_minute,audio_minute,chat_package}` from `RevenueShareCalculator::split`.
  - It returns **403 for unpaid girls** (`:97-111`).
  - The app and website already parse it.
- Carousel: the app has no `PageView`. Reusable patterns exist: `WidgetsBindingObserver`/`TickerMode` in `story_viewer_page.dart` and `MediaQuery.disableAnimationsOf`. The website has scroll-track, `prefers-reduced-motion` and `visibilitychange` patterns.

**Findings**
- No backend endpoint is needed for phase 1. The existing endpoints give everything. Earnings must be displayed from the server's `earnings_paise`, never computed on the client.
- **Blocker (owner):** owner decision A2 (`owner-decisions.md:10,56`) bans earning promises in in-app copy. A factual "your plan pays ₹X per video minute" card may be acceptable. "Earn up to ₹N/day" is not.
- **Blocker (owner):** in the Android release build no coins can be bought. Advertising priced packs there promotes digital goods with no Play path. Any "buy on web" hint is steering. Prices from the backend will also be wrong once Play prices differ (owner decision: Play prices higher).
- A carousel is not justified for 1–3 items. Static cards are simpler and cheaper on battery, and they avoid the WCAG 2.2.2 pause requirement.

### C. Remove Today Activity

**Implementation found**
- App: `_Activity` at `home_hero.dart:113-153` and `BoyHomeActivity` at `boy_home_welcome.dart:90-269`. Website: `<aside class="nc-today-activity">` in `HomeCallHero`.
- Data used:
  - `online_count` from `/home/active-profiles` (still used by the boys' "Online now" header);
  - Liked-You `meta.total` (still used by the Liked-You sections);
  - `/chat/unread-count`.
- In the app, `HomeBloc` fetches the unread count only for this panel (`home_bloc.dart:83,102,161-163,179,287-293`). The shell already loads it for the nav badge, so removing the panel drops one duplicate request per Home load. On the website the count comes from the app root and still feeds the badges.

**Result:** no backend query or endpoint becomes dead. Only the `home.hero.activity_*` language keys and the `decisions.md:852` note go stale. The website uses `homeHeroLoading` as the Home-loaded signal (`App.tsx:1329-1334`), and several tests key on the greeting heading.

### D. Story settings not synchronizing

**Implementation found**
- Admin: `GET` and `PUT /admin/stories/settings`. The PUT needs `stories.settings.manage` and `admin.mfa.recent` (`routes/web.php:134-135`). The controller is `Admin/StorySettingsController.php:27-42`.
- The setting lives in the single-row `story_settings.enabled`. `StorySetting::current()` (`app/Models/StorySetting.php:38`) is read fresh on every request; there is **no cache and no config cache**.
- Clients read it through `GET /api/{v1|mobile/v1}/home/stories/settings` (`Api/Website/StoryController.php:55`).
- When stories are off, the backend blocks access as follows (verified):

| Endpoint | Response when off |
|---|---|
| feed | 404 (`StoryFeedService.php:29`) |
| Home payload | stories empty (`HomeController.php:544`) |
| upload | 403 (`StoryController.php:89`) |
| show / media / view / react / comment / reply / report | 404, via `StoryAccessService.php:88` |

- When stories are off, owners can still list and delete their own stories. Approval, the 7-day auto-reject and the hourly expiry prune keep running.
- On save, `StoryPageUpdates::settingsChanged()` sends `MemberPageUpdated` (`ShouldBroadcast`, **queued**) to `App.Members.boy` and `App.Members.girl`.
- The website re-reads the settings with `no-store` on every Home mount and on the hint (`App.tsx:1748,1777,1940`).
- Flutter `StoriesRailBloc` is created once per Home shell (`home_module.dart:67`). It reloads only on a realtime hint, a socket reconnect or pull-to-refresh (`stories_rail_bloc.dart:65-102`). There is **no resume or tab-reselect refresh**.

**Root cause**
- **Verified:** the Flutter rail depends entirely on the realtime hint.
- **Checked 2026-12-20:** the default `queue:work` and `reverb:start` are running on this PC. A stopped worker is therefore not the current cause. The likely cause is a missed hint (socket down, which matches the unstable ngrok link) with no resume refresh to recover.
- **Secondary (verified in code):** when admin MFA step-up is older than 10 minutes, the PUT is redirected (303) to the MFA page. The write is not replayed, but the dialog closes as if it saved (`RequireRecentAdminMfa.php:35-51`, `Settings.tsx:34`). In local mode MFA is not enforced, so this applies to staging and production.
- **Also verified:**
  - Girls awaiting verification or Host Terms acceptance cannot join `App.Members.*` (`channels.php:18-29`), so they get no hint.
  - A disabled feed returns 404, which Flutter treats as "profile incomplete" (`stories_rail_bloc.dart:183-185`).
  - The open story viewer ignores the switch (`viewer_bloc.dart:107-120`).

### E. Call history deletion

**Implementation found**
- `call_sessions` holds one shared row per call, with per-side `caller_hidden_at` and `callee_hidden_at` (`2026_11_19_000004_add_history_hidden_to_call_sessions.php`), indexed by `(caller_id, caller_hidden_at)` and `(callee_id, callee_hidden_at)`.
- `GET /calls` uses `CallService::history()` (`:574-590`): a UNION of two indexed branches, paged, with `per_page` at most 50.
- `DELETE /calls/{call}` uses `CallService::hide()` (`:548-572`):
  - returns 404 to non-participants, so there is **no IDOR**;
  - returns 409 while the call is unfinished;
  - runs in a transaction with a row lock and is idempotent;
  - is throttled at `20,1` (`routes/api/member.php:155`).
- Cross-device sync uses the actor's own `calls` channel hint (`BroadcastMemberPageUpdates.php:165,182`).
- Flutter swipe (`call_history_tile.dart:114-130`, `calls_bloc.dart:222-246`) and the website (`customerApi.ts:518`, `App.tsx:3979-3992`) both call the API and roll back on failure.
- `QaCallHistoryHideTest` proves that hiding does not change ledger, coin or earnings totals, and that admin still sees the call. Account deletion keeps call rows (`nullOnDelete`).

**Root cause:** delete-one is complete. **Clear-all does not exist** on the backend, Flutter or the website. No money record is at risk from what exists today.

### F. Referral system (assessment only)

**Current state:** no referral code exists in any repo; a grep finds only `Referrer-Policy` and `noreferrer`.

**Verified strong points to reuse**
- The Razorpay webhook checks an HMAC over the raw body, caps the size and dedupes by event id plus body hash (`RazorpayWebhookController.php:20-54`).
- It handles `payment.captured`/`order.paid`, `refund.*` and all six `payment.dispute.*` events (`RazorpayWebhookProcessor.php:187-194`).
- `paid`/`paid_at` is set only after a server-side fetch checks amount, currency, order and capture (`CoinPurchaseService.php:285-316,569-577,776-782`).
- Unique keys exist on `provider_payment_id`, `provider_order_id`, `(user_id, idempotency_key)` and the ledger `idempotency_key`.
- Refunds claw back coins from the buyer exactly once.
- Phone numbers are unique and never reusable after deletion (`OtpChallengeService.php:80`, `AccountDeletionService.php:65`).
- Coins have no direct cash-out path.

**Gaps that make a 500-coin reward farmable today (verified)**
1. Disputes and chargebacks pause the buyer and hold hosts, but **take no coins back** and touch no third party (`DisputeSettlementService.php:76-81`).
2. Refund clawback debits only the buyer (`RefundSettlementService.php:63-111`). Nothing links a refund to an already-paid reward.
3. Reward coins would sit in the same balance as paid coins. Spending them pays a host 30% of ₹0.20 per coin, which she can withdraw. A colluding host can turn one reward into about ₹30 of cash (`RevenueShareCalculator.php:19,27`). `EarningsHoldService::hostsPaidBy` traces only the buyer's spends.
4. No durable abuse signals are stored:
   - no payment instrument identifier;
   - `push_devices.fid` is deleted when its token is revoked;
   - no sign-up IP for boys.
5. Demo, sideload-test and refunded purchases also go through `settle()`. A naive sum would count them (`CoinPurchaseService.php:142-193`; `CoinPurchase.php:31`).
6. `amount_minor` is in paise and includes GST. The owner must say whether "₹500" means gross or net.
7. The only deep link is the custom scheme `luvzy://open` (`AndroidManifest.xml:66-74`). Any app can claim a custom scheme. Verified App Links are needed for referral links.
8. Play Billing is not built, and Play refunds (Voided Purchases API / RTDN) are not ingested. Play purchases cannot qualify yet.

**Readiness:** attribution only (codes, a `referrals` table, a sign-up field, risk signals) can be built now. **Reward payout is not ready** until all of these exist:
- a live payment path (Razorpay Live under India alternative billing, or Play Billing) with refund ingestion;
- risk-signal capture;
- a hold, re-check and reversal flow;
- owner decisions on the GST basis, the clawback policy and the caps.

### G. Incoming call popup and call handling

**Architecture (verified)**
- Routes (`/api/v1/calls`):
  - `POST /` (direct, random or profile key);
  - `GET /incoming`;
  - `/{id}/accept|reject|cancel|end|heartbeat|token`;
  - the Agora webhook `POST /api/v1/agora/notifications`;
  - a signed lock-screen decline route.
- One active call per girl is enforced by user-row locks in `CallService::attempt` (`CallService.php:917-937`), not by a DB constraint. `call_sessions` has unique `channel_name` and unique `(caller_id, idempotency_key)`.
- Calls ring for 45 s (`config/agora.php:31`). `calls:sweep` runs every minute and marks missed calls. Missed calls from 3 different callers set the girl offline automatically (`MissedCallPresenceGuard.php:90-97`).
- Pushes:
  - `call.incoming` is data-only, HIGH priority, with TTL equal to the ring time left;
  - `call.cancel` is NORMAL priority, TTL 60 s, collapse key `call-{id}`;
  - both are sent by `SendCallPush` on the `push` queue.
- In the app:
  - foreground: Dart polls every 3 s, plus realtime/FCM nudges, and shows the `IncomingCallHost` overlay;
  - background, locked or killed: the native `LuvzyMessagingService` posts a CallStyle notification with a full-screen intent on channel `luvzy_incoming_call` (importance HIGH, CATEGORY_CALL);
  - duplicates are dropped through `HandledCallStore` and `AppVisibility.pending`;
  - the foreground service type is `microphone|camera`.

**Root causes of "popup not shown"**
1. **High, verified.** `CalleeReachability.php:31-36` treats a girl as callable when she is online, active and verified. It never checks that a device can ring her.
   - The website lets her go online (`App.tsx:531`), but the website cannot receive calls (`callSession.ts:1-7`, parked).
   - With no device, `SendCallPush.php:98` skips the push as `no_device` and the call rings nowhere for 45 s.
2. **High, verified in code; depends on production config.** The incoming-call push goes through the same master, template and audience switches as marketing notifications (`CallSessionPushObserver.php:66-83`, `AutomaticNotificationPolicy.php:44-66`). Turning marketing off for girls silently stops background and lock-screen rings.
3. **Medium; code verified, trigger needs a device test.** Native code treats the app as foreground from `onResume` to `onStop` (`MainActivity.kt:48,82`). Dart treats `inactive` as background (`incoming_call_bloc.dart:92,231-237,253`). With the notification shade down or in split screen, the native side starts the ringtone and posts nothing, while Dart drops the nudge. The result is ringing with no screen.
4. **Medium, verified.** `IncomingCallRinger.kt:80-99,110` reports success even when notifications are blocked. The device already reports `notifications_permission` to the server (`PushDeviceController.php:47`), but the call path ignores it. The warning banner appears only on the Calls page.
5. **Medium, verified absent.** There is no battery-optimisation or Samsung "deep sleeping apps" guidance. A force-stopped or deep-sleeping app receives no FCM.
6. **Medium, verified.** `call.cancel` is sent at NORMAL priority (`CallPushMessages.php:66-69`), so a ring can go stale under Doze after the boy cancels.
7. **Low, verified.** The ring deadline is computed from the time the push arrives, not from the server's expiry (`LuvzyMessagingService.kt:36`).
8. **Medium, suspected.** `/calls/incoming` shares the 120/min `throttle:api` budget (`routes/api/member.php:146,151`). A 429 is swallowed silently (`incoming_call_bloc.dart:277`).
9. **Low–medium, deployment.** If a single worker serves both `push` and `push-bulk`, a 60–80 s bulk job can delay a call push past its expiry.

Device observation on M05: the `USE_FULL_SCREEN_INTENT` app-op showed a `rejectTime` about 5 h earlier. A full-screen intent was refused at least once, so the ring fell back to a heads-up notification. The cause was not determined. **Needs device test.**

**Scenario table**

| # | Scenario | Verdict | Basis |
|---|---|---|---|
| 1 | Online, app in foreground | OK / RISK | Poll plus nudge shows the overlay; a 429 can hide it (8) |
| 2 | App in background | OK | Native CallStyle notification and full-screen intent |
| 3 | Phone locked | NEEDS DEVICE TEST | Full-screen intent; only heads-up if FSI is denied (Play install, M05 app-op) |
| 4 | App terminated | OK | Native service runs without Flutter |
| 5 | Already in audio call | OK | `isBusy` returns 409; no push sent |
| 6 | Already in video call | OK | Same as 5 |
| 7 | Incoming during active call | OK | Server rejects it; app has a `callInProgress` guard |
| 8 | Two boys call at once | OK | Row locks serialise; the second caller gets `host_busy` |
| 9 | Accept while another is pending | OK | A second ring for the same girl cannot exist |
| 10 | Girl rejects | OK | `closeRinging` under lock, then a cancel push |
| 11 | Caller cancels before answer | RISK | NORMAL-priority cancel can leave a stale ring (6) |
| 12 | Network drops while ringing | RISK | Ring deadline overshoot (7) |
| 13 | Reconnects while ringing | OK | Poll resumes; FCM delivered within TTL |
| 14 | FCM delayed or duplicated | OK / RISK | Duplicates dropped; deadline overshoot (7) |
| 15 | Process killed by Android | NEEDS DEVICE TEST | Fine unless OEM force-stop |
| 16 | Notifications denied | BUG | Silent; server still says online (1, 4) |
| 17 | Battery restrictions | BUG / RISK | Not handled (5) |

A girl cannot join two active calls: verified by the row-lock design (scenarios 5–9).

### H. Android back-button navigation

**Implementation found**
- `luvzy-app/lib/core/navigation/app_back_handler.dart:93-110` already does the right thing, in this order:
  1. run back-blockers;
  2. close a dialog or sheet;
  3. pop the page;
  4. go to the Home tab;
  5. on Home, "press back again to exit" within 2 s.

  Its tests pass, but they call `binding.handlePopRoute()` directly (`test/core/navigation/app_back_handler_test.dart:62`).

**Root cause (verified in source; device confirmation pending)**
- `android/app/build.gradle.kts:44` sets `targetSdk = 36`, and the manifest has no `enableOnBackInvokedCallback`. Android 16 then uses predictive back by default.
- Flutter 3.32.8's default navigation-notification handler sends `SystemNavigator.setFrameworkHandlesBack(canPop)` (`widgets/app.dart:1437-1449`, `navigator.dart:3713-3714`). The value is **false** on:
  - Home and every shell tab;
  - pages opened with `context.go` (Settings, Safety, Help, Edit Profile, Delete Account; `my_profile_page.dart:178-284`);
  - the ringing overlay, which is not a route.
- The OS then handles back itself and exits the app, so `AppBackHandler` never runs.
- The M05 runs Android 16, so it is affected.
- That "Android 16 + targetSdk 36 enables predictive back by default" is from platform knowledge, not re-read from current Android docs in this session.

**Secondary findings (verified)**
- Drill-down pages are opened with `go`, not `push`. After the main fix, system back from those pages would go Home instead of to the parent page.
- There is **no unsaved-changes guard** anywhere: no matches for unsaved/discard/dirty. `BusyBackGuard` only blocks back while a send is in progress. Typed text can be lost in Edit Profile, the chat composer (`thread_page.dart:236`), a new support request, and Create Story.
- The live-call page uses `PopScope(canPop:false)` (`live_call_page.dart:530-575`). Back minimises to picture-in-picture or asks before ending, so **back never ends an active call today**.
- While a call is ringing, back on Android 16 backgrounds the app; native ringing continues.
- Website: the member-profile Back button calls `navigate(-1)` (`App.tsx:2881`), which leaves the site when the profile was opened from a direct link.
  - Modals do not use browser history; Escape closes them.
  - Web calling is parked, so there is no call-page concern.

### I. APITxT delivery webhook

**Implementation found (complete and tested)**
- Route: `POST` to `routes/api_sms.php:11-14`, loaded at `routes/api.php:48`. The path carries a token matching `[A-Za-z0-9_-]{32,128}`, and the route is throttled at `600,1`.
- No session or CSRF middleware applies, so no exemption is needed.
- `ApiTxtDeliveryWebhookController.php`:
  - answers 404 when the token is unset (`:37-41`);
  - compares the token with `hash_equals`;
  - limits wrong-token attempts to 30 per minute per IP;
  - caps the body at 256 KB and refuses multipart;
  - accepts at most 500 items with 20 reports each.
- `ApiTxtDeliveryReportProcessor.php:56-97`:
  - matches on `provider` + `request_id` with `status='sent'`, under `lockForUpdate`;
  - never creates a row, and repeated reports have no effect;
  - never downgrades a final status;
  - lets a newer final status win only by its date (read as India time);
  - never stores the phone number, and masks runs of 6+ digits.
- The sender stores `data.request_id` from the send response (`ApiTxtSmsOtpSender.php:92-98`).
- The admin page shows "webhook not configured" and `lastReceivedAt` (`ApiTxtAnalyticsProvider.php:189-204,260,419`).
- `tests/Feature/ApiTxtDeliveryWebhookTest.php` has 18 tests.

**Root cause (configuration):** `APITXT_WEBHOOK_TOKEN` is empty in the local `.env`; the value was not printed. Its production value is unknown. The callback URL is not registered in the APITxT dashboard.

**Code gaps (verified)**
- `SmsSendLogRecorder.php:46,55` marks every sent row `pending`, even when `request_id` is null. Such rows can never match a report and stay pending forever, as do rows sent before the webhook was configured.
- `ApiTxtDeliveryReportProcessor.php:18-20` is missing SMPP failure codes (`REJECTD`, `DELETED`, `UNKNOWN`). Interim states (`ACCEPTD`, `ENROUTE`, `SUBMITTED`) move a row from pending to unknown.
- There is no alert when reports stop arriving.

**OTP wording (verified):** login and link OTPs expire after **5 minutes** (`OtpChallengeService.php:319`). The `addMinutes(10)` at `:461` is the registration-token window after a correct code. The SMS text comes from the DLT template held in the APITxT dashboard, which reportedly says 10 minutes. Users will see codes expire at minute 5.

**APITxT security:** APITxT documents no signature. IP allowlisting depends on APITxT publishing its callback IPs. The path token appears in access logs (known item SEC-M-05).

---

## Part 4 — Google Play compliance

Sources are official Google pages fetched on 2026-12-20 unless noted. "Requirement" means confirmed in policy text. "Concern" means reviewer discretion, not a proven violation.

| Policy area | Status for LUVZY | Evidence / source |
|---|---|---|
| User Data, privacy and Data safety | Requirement: the Data safety form must reflect third-party SDK collection (Firebase, Agora, Razorpay). Already tracked in `google-play-compliance.md` §6. Referral risk signals (F) and Install Referrer would add declarable data. | answer/10787469, answer/18977446 |
| Account deletion | Requirement: deletion in the app plus a web link. Both exist (A3 web OTP deletion, uncommitted). Call-history hide is not account deletion. The privacy policy should say that hiding a call keeps the record for billing and disputes. | answer/13327111 |
| UGC and moderation | Requirement: terms acceptance before UGC, robust moderation, and in-app report and block. Stories (D) keep moderation when disabled. Verify that report and block exist in stories, chat and call screens before submission. | answer/9876937 |
| Dating / compensated dating | **Concern (highest, already A2).** The text bans "compensated dating ... where one participant is expected or implied to provide money, gifts, or financial support to another". Issue B's girls' "estimated earnings" promo and F's purchase-linked referral rewards would both **add weight** to this reading. Restrict Minor Access is a requirement. | answer/9878810, answer/16838200; `owner-decisions.md` A2 |
| Payments and Play Billing | Requirement: coins must use Play Billing, or India alternative/user-choice billing after enrolment. Enrolment needs the Alternative Billing APIs, PCI DSS certification and transaction reporting within 24 h. Steering to Razorpay is forbidden. B's boys' promo must not show prices or link out in the Android build. Offering alternative billing to only some users is not documented for India. | answer/9858738, answer/13306652, answer/13821247 |
| Referral and reward mechanisms | No official rule on referral rewards tied to purchases was found. The incentivised ratings/reviews ban and the manipulation-of-installs rule apply only if a referral is tied to ratings or installs. Concern: free coins as a "promotion" next to steering rules. Keep rewards purely in-app and never link out. | answer/18977446; 2017 Android Developers blog |
| Misleading claims | Requirement: no false or misleading claims in the listing or app. "Estimated earnings" must be factual per-unit plan rates, never projections. | answer/9888077 |
| Financial features declaration | Requirement: every developer completes it. Whether host withdrawals or rewards fall under "digital wallets" or "rewards" is a judgment call. No official statement either way. | answer/13849271 |
| Full-screen intent | Requirement: on Android 14+ the permission is granted by default only to calling or alarm apps, via a Play Console declaration. Non-qualifying apps must degrade gracefully. LUVZY has a heads-up fallback. Concern: a reviewer may question whether a dating app's core function is calling. | answer/13392821 |
| Foreground services | Requirement: on Android 14+ each FGS needs a type plus a Play Console declaration with a demo video. `microphone\|camera` during calls is correct. `phoneCall` would need `MANAGE_OWN_CALLS` or Telecom. | developer.android.com FGS types; answer/13392821 |
| Notification permission | Requirement: POST_NOTIFICATIONS at runtime on Android 13+. G finding 4: the call path should respect a denial and guide the user. | developer.android.com notification-permission |
| Background execution and battery | No official Play page was found for `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS`. Treat it as a risk and **do not add it**. Open the battery settings screen with `ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS` instead, which needs no permission. | not found / unverified |
| Target API | Requirement met: API 36 has been required since 2026-08-31 and the app targets 36. | answer/11926878 |
| SDK compliance / permissions | NFC appears in the installed profile APK, source unknown. Confirm the merged release manifest before submission. | device `dumpsys package` |

Not found or unverified:
- official text on referral rewards;
- official text on "earn money" claims;
- per-user eligibility for alternative billing in India;
- India fee terms after the Supreme Court hearing on 2026-12-01.

---

## Part 5 — Recommended architecture

**A. Battery**
- In `IncomingCallBloc`, poll only while the socket is down. Keep a 30–60 s safety poll while it is live.
  - This copies the existing `support_thread_bloc.dart:106` pattern: `_watchChanges.isLive`.
  - Keep the immediate poll on start and on `IncomingCallServerChanged`.
- Use `ownChannelOnly: true` for the calls repository.
- In Explore, skip the first-page reload for presence-only batches.
- While the app is in the background, record a "dirty" flag and reload once on resume.
- Stop `RealtimeHub` 30–60 s after the app goes to the background, unless a call is active, and restart it on resume. Incoming calls are unaffected because they arrive by native FCM.
- Apply the same `isLive` rule to the 4 s chat poll.
- Pause the 15 s gated-screen polls while the app is in the background.
- Optional backend change: drop `calls` from the shared-audience hint list. First confirm that boys' call history does not show live presence.

**B. Home promos.** Phase 1 reuses existing endpoints; no new endpoint.
- **Boys:**
  - website: the first 3 packs by `display_order` with the backend price; the button goes to `/wallet`;
  - Android app: **hide** the promo until `payments.enabled && checkoutEnabled`; never show a backend price in the app, because Play prices must come from Play product details.
- **Paid girls:** one static card showing her own plan's three server values (`earnings_paise`). No projections, no other plans, no commission figures. The button goes to the host-plans screen.
- **Unpaid girls:** a fallback card or nothing (owner decision).
- Use static cards instead of a carousel. If a carousel is insisted on:
  - 6 s autoplay only with 2 or more slides;
  - stop on reduced motion or a screen reader, in the background, off-screen, or on touch;
  - provide a visible pause control on the website (WCAG 2.2.2).
- Keep Start Random Call and Explore People in a slim header, because girls have no other random-call entry point.
- A later admin-curated `/home/promos` endpoint would need a migration and is level 3. Build it only if the owner wants curation.

**C. Today Activity**
- App: remove the panel widgets, and remove the unread wiring from `HomeBloc` (`_loadUnread`, `GetChatUnreadCount`, `WatchChatChanges`, `HomeUnreadRefreshRequested`).
- Website: remove the `<aside>` and the `unreadChats` dependency of `homeHeroLoading`.
- Remove the unused strings.
- No backend change.

**D. Story settings**
- Backend:
  - send the settings change with a `ShouldBroadcastNow` variant (admin-only and rare), so delivery does not depend on the queue;
  - answer a disabled feed with a distinct `stories_disabled` code (403 or 410), not 404;
  - memoise `StorySetting::current()` per request with `once()`;
  - add no cross-request cache.
- Flutter:
  - refresh the rail on app resume and on Home-tab reselect, throttled to about once per 30 s;
  - map `stories_disabled` to "hidden";
  - close the open viewer on disable.
- Admin: after an MFA step-up interruption, show "Not saved — confirm and save again" and keep the form values.
- Product decision: approving stories while they are off starts the expiry clock. Accept that, or show a hint in the admin queue.

**E. Call history clear-all**
- `POST /calls/history/clear {up_to_id}`, throttled at `5,1`.
- Store a per-user watermark: `users.call_history_cleared_through_id`, or a one-row-per-user table. Set it to `max(existing, min(up_to_id, lowest_unfinished_call_id − 1))`.
- Add `id > watermark` to both branches of `history()`.
- Use **no bulk UPDATE** of `call_sessions`. That avoids locking billing rows and stalling heartbeat billing.
- `show()` still opens a cleared call by id (rating and dispute links). Admin queries ignore hides and the watermark.
- Flutter: "Clear call history" in the Calls menu, with a confirmation dialog. Website: the same.
- Existing swipe-to-delete stays as is. An undo toast is optional.

**F. Referral (when approved; level 3)**
- **Codes and links:** use a typed code plus an App Link share URL `https://<domain>/r/CODE`. It falls back to the website `/register?ref=CODE` or to Play with `referrer=ref%3DCODE`.
  - A QR code may encode that link for display only; the phone camera opens it.
  - **No in-app QR scanner and no QR image upload.** They add an untrusted-image parser for little UX gain.
  - The Play Install Referrer only prefills the field; the server always validates the code.
- **Schema:**
  - `referral_codes`: unique `user_id`, unique `code`; random 8-character Crockford base32, never `public_id` or a phone number.
  - `referrals`: **unique `referred_user_id`**, a CHECK that referrer ≠ referred, snapshots of both account types, status (pending → qualified → rewarded, or rejected / reversed / expired), `risk_flags`.
  - `referral_rewards`: **unique `referral_id`**, status (pending_hold, credited, voided, reversed), ledger keys `referral-reward:{id}` and `…:reversal`.
  - `referral_qualifying_purchases`: unique `coin_purchase_id`.
  - `user_risk_signals`: HMAC'd values for IP /24, install UUID, Android ID hash and payment instrument.
- **Flow:**
  1. After commit of a settle, refund or dispute event, a job `EvaluateReferral` locks the referral row.
  2. It computes `SUM(amount_minor − refunded_minor)` over live, non-test, non-sideload purchases with status paid or partially_refunded that have no open or lost dispute.
  3. At the threshold, it inserts a pending-hold reward.
  4. A release job re-checks the total and the account states, then calls `MemberWalletService::credit`.
  5. The lock order is referral, then reward, then wallet. The unique keys make a double credit impossible.
  6. A daily sweep catches anything missed.
- **Clawback:**
  - Policy A (hold period; a refund or dispute before release voids the reward). Recommended.
  - Policy B (after release, debit the referrer up to his balance, record the shortfall and hold the hosts he paid). Recommended on top of A.
  - Policy C (no clawback). Not recommended.
- **Scope at launch:** boys refer boys only. Cap rewards per referrer, for example 10 a month and 50 in total, as an admin setting.
- **Website parity:** the same optional code field on `/register` (`App.tsx:482`) and the same server validation.
- **Play:** count Play-billed purchases only once server-side verification and RTDN/voided-purchase ingestion exist. Keep reward copy neutral; do not market it as a way to fund hosts.

**G. Incoming calls**
- **Server reachability:**
  - On create, return 409 `host_offline` unless the girl has at least one live push device (an unexpired token) whose `notifications_permission` is not `denied`.
  - Block or warn when a girl goes online on the website without a ring-capable device.
- **Exempt `incoming_call`** from the master, template and audience marketing switches, or warn prominently in admin.
- **Push priority and expiry:** send `call.cancel` at HIGH priority. Add `ring_expires_at_ms` to the payload; native code uses the earlier of the server expiry and local receipt + 45 s.
- **Foreground state:** Dart treats `inactive` as foreground (polling stops only on `paused`, `hidden` or `detached`), so native and Dart agree.
- **Notifications blocked:** `IncomingCallRinger.post()` checks `notificationsReady`.
- **Go-online checklist:** notifications, full-screen intent, battery / Samsung "never sleeping apps". Open settings with intents only; do not use `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS`.
- **Throttling:** give `/calls/incoming` its own rate limiter, like `chat-read`.
- **Deployment:** run a dedicated worker for the `push` queue, separate from `push-bulk`.

**H. Back navigation**
- Pass `onNavigationNotification` to `MaterialApp.router` in `lib/app.dart:36` so the framework always reports that it handles back while attached. Every back press then reaches `AppBackHandler`.
- Rejected alternatives:
  - `enableOnBackInvokedCallback="false"`: native config and deprecated;
  - a root `PopScope`: it would skip the Home and exit steps.
- Change drill-down `go` calls to `push`. After saving, `pop`.
- Add a shared `UnsavedChangesGuard` (`PopScope(canPop: !dirty)` with a discard dialog) to Edit Profile, the chat composer, new support request and Create Story. App-bar back must use `maybePop`.
- The live-call screen stays as is: back minimises to PiP or asks before ending.
- Website: when `location.key === 'default'`, the profile Back button goes to a fallback route instead of `navigate(-1)`.

**I. APITxT**
- **Owner configuration:**
  1. Generate a 64-hex token and set `APITXT_WEBHOOK_TOKEN` in production.
  2. Run `php artisan config:cache`.
  3. Register `https://<api-domain>/api/v1/sms/apitxt/delivery-reports/<token>` in the APITxT dashboard.
  4. Send one real OTP and confirm the row becomes delivered and `lastReceivedAt` updates.
- **Code:**
  - add the SMPP failure codes;
  - add an interim "still pending" class that never overwrites a final status;
  - record `unknown` (`no_request_id`) when there is no request id;
  - add a scheduled sweep that marks rows still pending after 72 h as `unknown` (`no_report`);
  - add a warning when no report has arrived for 24 h;
  - a one-time backfill of old rows is a DB write and needs owner approval.
- **OTP wording (owner chooses):**
  - (a) change the DLT template to 5 minutes, which needs DLT re-approval; or
  - (b) raise the OTP TTL to 10 minutes; the brute-force limit stays at 5 attempts per challenge.

**Shared versus platform logic:** all business rules stay on the server: reachability, stories enforcement, the history watermark, referral qualification and reward, delivery status, and earnings values. Clients only display. Platform-specific work is limited to Android back handling, the Android battery and notification checklist, and lifecycle and polling in Flutter.

---

## Part 6 — Implementation sequence

| Order | Work package | Level | Depends on | Notes |
|---|---|---|---|---|
| 0 | Owner and config, no code: APITxT token and dashboard; OTP wording choice; check the production admin notification switches for girls (G2); run the production `notification_deliveries` query below; answer the B and F questions | — | — | Unblocks G, I, B, F |
| 1 | **G-server:** reachability rule (409 `host_offline`), exempt `incoming_call` from marketing switches, cancel at HIGH priority, `ring_expires_at_ms`, separate limiter for `/calls/incoming`, dedicated `push` worker | 3 (public API contract, push) | 0 (query confirms the cause) | Security and policy: no silent failures |
| 2 | **H:** `onNavigationNotification`, `go`→`push`, `UnsavedChangesGuard`, website `navigate(-1)` fallback | 2 | — | Independent of 1; can run in parallel |
| 3 | **E:** clear-all with watermark (migration on `users` or a new table) | 3 (migration, money table read path) | — | Parallel with 1–2 (disjoint files) |
| 4 | **G-app + A1 together:** Dart `inactive` handling, `notificationsReady`, go-online checklist, **and** the incoming-call poll gating | 2 (native Kotlin edits make it 3) | 1 | Same file, `incoming_call_bloc.dart`; must be one package |
| 5 | **A2–A5:** `ownChannelOnly`, Explore presence skip, socket lifecycle, chat poll, gated-screen polls | 2 | 4 | Then on-device battery A/B |
| 6 | **D:** `ShouldBroadcastNow`, `stories_disabled` code, Flutter resume/reselect refresh, viewer close, admin MFA notice | 2 | — | Parallel with 3–5 |
| 7 | **I-code:** status mapping, no-request-id handling, stale sweep, silence alert | 2 | 0 | Parallel |
| 8 | **C:** remove Today Activity (app and website) | 1–2 | 0 (where the hero buttons go) | Before 9 (same files) |
| 9 | **B:** home promos per the owner's answers | 2 | 8, 0 | Android boys' promo hidden until purchases work |
| 10 | **F-attribution:** codes, `referrals`, sign-up field, risk signals, App Links | 3 | owner go-ahead | Native App Links config |
| 11 | **F-rewards:** hold, release and reversal; dispute clawback | 3 | 10, live payment path (A1 Play billing or Razorpay Live under alternative billing), owner policy choices | Not before Play billing exists |

Read-only production query for step 0 (decides G priorities; run with permission):
`SELECT push_status, skip_reason, COUNT(*) FROM notification_deliveries WHERE template_key='incoming_call' AND created_at > NOW() - INTERVAL 7 DAY GROUP BY 1,2;`
- Many `no_device` rows confirm G1.
- `master_off`, `audience_off` or `type_off` rows confirm G2.
- `expired` rows confirm G9.
- Mostly `accepted` alongside missed calls points to the device side (G3–G5).

---

## Part 7 — Regression testing plan

**Backend APIs (phpunit, one run at a time, `-d memory_limit=1G`)**
- **G:**
  - create returns 409 when the girl has no live device, or only a device with notifications `denied`; succeeds with a live device;
  - the incoming-call push is sent with the marketing master switch off;
  - cancel is sent at HIGH priority;
  - the payload carries `ring_expires_at_ms`;
  - `/calls/incoming` uses its own limiter;
  - the existing call concurrency suites still pass (two callers to one host; accept/cancel race) on MySQL.
- **E:**
  - clear-all hides only finished calls up to `up_to_id`; ringing, active and newer calls stay visible;
  - the other participant is unaffected;
  - ledger, earnings, ratings, gifts and admin pages are unchanged;
  - repeating is harmless, and a lower `up_to_id` never lowers the watermark;
  - pagination totals are correct;
  - 429 on rapid repeats;
  - `show()` still opens a cleared call.
- **D:**
  - with stories disabled, feed, home, upload, media, react, comment and view fail for non-owners, while the owner's `mine` and delete still work;
  - the disabled feed returns the `stories_disabled` code;
  - a PUT without recent MFA leaves the row unchanged;
  - the settings broadcast is sent immediately (not queued).
- **I:**
  - `REJECTD` is classified as failed; `ACCEPTD` keeps the row pending;
  - a row with no request id becomes `unknown`;
  - the sweep touches only rows still pending after 72 h;
  - all 18 existing webhook tests pass;
  - the OTP TTL matches the chosen option.
- **F (when built):**
  - unique `referred_user_id` under concurrent registrations;
  - self-referral rejected; the code is accepted only at registration;
  - code validation is throttled and leaks nothing;
  - two concurrent qualifying purchases produce exactly one reward (MySQL harness, both lock orders);
  - exactly ₹500 qualifies and ₹499.99 does not;
  - demo, test-mode and sideload purchases are excluded;
  - a refund before release voids the reward; a refund after release reverses it up to the balance and records the shortfall;
  - an open or lost dispute blocks release, and a won dispute releases it;
  - job replay and webhook redelivery credit only once;
  - caps are enforced; a shared instrument, device or IP flags the referral;
  - `payments:audit-consistency` still shows 0 discrepancies.

**Payment and coin systems:** run the full FinancialMySql suite (84 tests) after E and after any F work. Confirm wallet, earnings and withdrawal totals are unchanged by C, D, E, H and I.

**Admin panel**
- Stories settings save, including the MFA step-up path.
- The incoming-call notification switch warning or exemption.
- The APITxT page shows `lastReceivedAt` and the silence warning.
- Call pages still list hidden and cleared calls.

**Android (Flutter tests, one process at a time, plus devices)**
- Unit and widget tests:
  - **H:** a `SystemChannels.platform` test expects `setFrameworkHandlesBack(true)` on Home, a tab, a page opened with `go`, and while ringing. The existing 10 `app_back_handler` tests still pass. The guard dialog shows, and discarding pops the page.
  - **A/G:** a fake_async test shows that with `isLive=true`, 30 s produce at most 1 `getIncomingCall`; with `isLive=false`, 10. A presence-only hint does not reload call history. `inactive` keeps polling and keeps the ring screen.
  - **D:** resume triggers a rail reload; `stories_disabled` hides the rail without showing "profile incomplete"; the viewer closes on disable.
  - **E:** clear resets the list; a failure restores it.
  - **B/C:** promo by role; Android release hides boys' prices; an unpaid girl's 403 shows the fallback; the carousel (if built) pauses under `disableAnimations` and in the background; the Today Activity widgets are gone; nav badges still update.
- **Device matrix:** M05 (Android 16), plus one Android 13 or 14 device, plus ideally a non-Samsung OEM. Use release-like builds, and **install from Play internal testing** for the full-screen-intent behaviour.
  - Back: key event 4 and gesture back on Home (2 presses to exit), on a tab (goes Home), on Settings (goes to My Profile), while ringing (no exit), and during a live call (PiP or confirm, never hang up).
  - Calls: scenarios 1–17 from Part 3 G, including: shade pulled down while a call arrives; notifications denied; Samsung "deep sleeping apps"; app force-stopped; airplane mode toggled while ringing; boy cancels after 2 s under Doze (`adb shell dumpsys deviceidle force-idle`).
  - Battery A/B: `dumpsys batterystats --reset`; 30 min on Home with a girl account and the app open, on Wi-Fi and on mobile data, before and after A1–A5. Compare "Mobile radio active", packets and the app's mAh.

**Website (vitest, tsc, lint, Playwright)**
- Home tests that use the greeting as the "loaded" marker need a new marker. Today Activity is gone. Promo by role.
- `prefers-reduced-motion` and the pause button, if a carousel is built.
- Clear-all with confirmation.
- Stories hide on the realtime hint and on remount.
- The referral code field (F).
- The profile Back fallback from a direct link.

**Background execution and notifications**
- FCM delivery with the app killed or in Doze.
- No leftover foreground service after a call.
- The socket stops 30–60 s after the app goes to the background and resumes cleanly.
- POST_NOTIFICATIONS denied: the go-online checklist blocks or warns, and the server refuses the call with `host_offline`.

---

## Part 8 — Final deployment recommendation

**NOT READY FOR PLAY STORE DEPLOYMENT.**

Reasons carried from the 2026-12-17/18 rounds (unchanged):
1. No Google Play developer account yet (owner, planned 19 Dec).
2. Play Billing and India user-choice billing are not built, so coins cannot be sold in the Android release (A1 plan exists).
3. Release keystore and final package id, VPS access, Agora staging verification and final legal text are still owner items.
4. The compensated-dating policy concern (A2) is open, and the A2 copy rewording is still awaiting owner review (`a2-copy-review.md`).
5. Play Console declarations are not yet filed: full-screen intent, foreground service (microphone and camera, with video), Data safety including SDKs, Financial features, Restrict Minor Access.
6. Audit fixes and the 2026-12-19 work are local and uncommitted; nothing is deployed.

New reasons from this audit:
7. **H:** on Android 16 (targetSdk 36) the back button exits the app from Home, tabs and many pages. This is a visible quality defect for every Android 16 user.
8. **G:** girls can be shown as online and callable with no working ring path. The incoming-call push can be silently disabled by marketing switches. Battery and notification blocks are not handled. This is the core revenue path.
9. **A:** the 3 s incoming-call poll and the shared-channel reload fan-out cause avoidable battery and data use.
10. **B and F** must not ship in their proposed form before the owner decides on: no coin prices in the Android build, factual-only earnings copy (A2), the referral prerequisites, and the clawback policy.

When items 7–9 and the Part 6 steps 0–7 are fixed and verified on devices, **the code side** would be "SAFE AFTER SPECIFIC FIXES". Play deployment as a whole stays NOT READY until items 1–5 are closed.

**What was not verified in this audit**
- No tests, builds or DB queries were run (audit only).
- Device-only claims still unproven:
  - G3 (`inactive` mismatch);
  - the cause of the M05 full-screen-intent rejection;
  - OEM kill behaviour;
  - the battery A/B numbers;
  - H on a device (the root cause is from Flutter source plus Android 16 platform behaviour).
- Production settings: admin notification switches, `APITXT_WEBHOOK_TOKEN`, queue worker layout.
- Details to confirm with APITxT: payload, status vocabulary, retries, callback IPs, date timezone.
- Whether Razorpay exposes a stable card fingerprint.
- India alternative billing terms after the 2026-12-01 Supreme Court hearing.
- No official Play text on referral rewards or earnings claims.
- The source of the NFC permission in the installed profile APK.

---

## Owner decisions after the report

- **2026-12-20 — A1/A2 (battery polling and fan-out): keep as is.** The owner chose not to change the 3 s incoming-call poll or the shared-channel reloads, so work packages 4 (the poll-gating part only) and 5 are dropped. The G-app fixes in package 4 are unaffected. Residual risks the owner accepted: server load grows with the number of open apps, and battery and data use stays as it is. The `/calls/incoming` rate-limit risk (G8) can still be fixed on its own with a separate limiter, without changing the poll.
