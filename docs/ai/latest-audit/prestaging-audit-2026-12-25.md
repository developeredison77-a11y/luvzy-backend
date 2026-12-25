# LUVZY pre-staging deployment audit (2026-12-25, afternoon)

Final status: **READY FOR STAGING DEPLOYMENT** for this change set (backend + app). The release-level blockers in `preprod-audit-2026-12-25.md` section 4 (account data deletion, Play coin purchase, legal placeholders, Firebase package registration) are unchanged and still need owner decisions before production.

## 1. Changes reviewed since the last staging deployment

Last staging deploy (owner, 2026-12-25 03:55 IST): backend `1d952e0`, app `125396f`, website `dd0ea10`. Website: no changes since. Everything below came from the real-device QA on staging (Realme boy caller on mobile data, Samsung M05 girl host on Wi-Fi).

| ID | Sev | Repo | Problem found on device | Fix |
|---|---|---|---|---|
| QA-02 | High | app | A media-token expiry after a short network drop made the caller app POST `/end` while the server still ran and funded the call (call 24) | On `tokenExpired` (disconnected or failed) the app recovers for up to 30 s: checks the server, fetches a token (reused while valid), `renewToken`, and leaves + rejoins the channel only when the link is down (never while connecting/reconnecting). 404/403/409 or the window end conclude from the server. Banned/rejected still conclude at once |
| QA-07 | Medium | app | With no server reachability the caller showed LIVE with a running timer for 5+ minutes after the server had ended the call (call 28) | Two consecutive network/timeout heartbeat failures show the existing Reconnecting state; any server answer clears it. The app never hangs up because of this; the server decides |
| QA-05 | Medium | backend | Chat pushes stopped after the first burst: the push coalesces while the inbox row `chat:{conversation}` is unread, and reading the chat never marked it read | `ChatMessagingService::markRead` marks that row read when the conversation is caught up (conversation row lock), then fires `MemberPageUpdated(['notifications','home'])` after commit |
| QA-04 | Low | backend | Host "Earned so far" during a call included the prepaid next minute (charged 40 s early) | Display-only: for ongoing calls the minute earnings shown are capped at started minutes (same `ceilMinutes` rule and `RevenueShareCalculator` split as billing). Stored earnings, ledger and billing unchanged; ended calls unchanged |
| QA-06 | Low | backend | Expected call refusals (ended, busy, offline, expired) were logged as ERROR | `CallException` with status < 500 is logged at info; 5xx still reported |
| QA-03 | Low | app | Profile button said "Video intro" but starts the confirmed paid video call | Label "Video call" (same as the website); confirmation and charging unchanged |
| R-1 | Medium | app | Review: a `failed(tokenExpired)` arriving while a peer-grace server check was running was dropped (Agora sends no later event), so the call could stay on Reconnecting with dead media while billing | `_startTokenRecovery` no longer skips while another check runs; rounds wait for it. Regression test fails on the old code, passes now |
| R-2 | Low | app | Review: the engine could start joining during the token request, then be left by a rejoin | `_linkSettling` re-checked right before renew/rejoin |

Business rules unchanged: instant withdrawals, referral ₹500 threshold and payment qualification, Play Billing (still parked locally) and payment code, commission and coin rates, 50 gifts per call, Razorpay TEST mode, app-only calling (`calls.app-only`).

## 2. Missing functionality and gaps

- Not verifiable on device: "a 15 s data drop keeps the call alive" (B14). On the Realme's Jio SIM, mobile data did not come back for about 3 minutes after `svc data enable` (calls 28, 29, 31), so the server correctly ended the calls after 60 s of silence. Calls 31 showed the fixed behaviour: Reconnecting on both phones, no `/end` from the caller, server reason shown after reconnect, billing consistent (9m06s, 10 minutes, 200 coins, ₹12.00).
- Not verified on device: Agora leave reason after a rejoin (backend ends on leave reasons 1, 3, 12 via NCS), remote/local video after a rejoin.
- QA-04 and QA-05 need the backend on staging before the device re-test.
- Open owner items from the previous audit are unchanged (section 4 of `preprod-audit-2026-12-25.md`).

## 3. Security and code quality

- Security review: PASS, no critical/high/medium. `markRead` runs after the participant check and only touches the viewer's own rows; `MemberPageUpdated` goes to the private user channel; the earnings payload is still host-only and can only go down; the token endpoint still enforces participation, call state and the funded horizon; no token is logged.
- Low: token recovery shares the `throttle:20,1,calls-action` bucket with `/end` (only the user's own client can use it up; worst case the server's 60 s rule ends the call). Optional: own `calls-token` bucket.
- Dependencies: `composer audit` clean. `pnpm audit --prod`: 1 moderate, axios < 1.22.0 (GHSA-26pv-57r2-4g6r) in backend admin (via `@inertiajs`, `laravel-precognition`) and website (via `agora-rtc-sdk-ng`), unchanged from before.
- Low, no fix: `send()` writes the chat notification after its commit, so a read in that gap can leave one extra push or one unread row that the next read clears. No data loss, no deadlock (lock order: conversation, then notifications).

## 4. Bugs, regressions and operations

- No regressions found in the full suites.
- Ops (staging server, read-only check): unattended-upgrades installed `libc6` at 06:17 IST and needrestart restarted MySQL (about 4 s down; 2 DB errors in the log). Production should schedule or hold automatic service restarts. Owner/server decision; nothing changed.
- Staging log since deploy: 12 ERROR lines, all expected call refusals (fixed by QA-06) or the MySQL restart. No 5xx in nginx since the deploy.

## 5. Files changed

Backend: `app/Services/Calls/CallPayloadBuilder.php`, `app/Services/ChatMessagingService.php`, `bootstrap/app.php`; tests `CallLiveEarningsTest` (new), `CallExceptionLoggingTest` (new), `ChatReceiptsTest`, display-only assertions in `CallBillingTest` and `QaAdversarialCallsTest` (stored and ledger assertions unchanged).

App: `lib/modules/calls/live_call/presentation/bloc/active_call_bloc.dart`, `active_call_event.dart`, `lib/modules/calls/data/services/agora_rtc_engine_gateway.dart`, `lib/modules/calls/domain/services/rtc_engine.dart`, `lib/core/text/app_text.dart`; tests `active_call_bloc_test.dart` (token recovery, server unreachable, R-1 regression), `call_fakes.dart`, `member_profile_page_test.dart`.

## 6. Tests executed (Windows, this session)

| Check | Result |
|---|---|
| App `flutter analyze` | No issues found |
| App `dart format` (changed files) | 0 changed |
| App full `flutter test` | +2912 ~18: All tests passed |
| Backend full phpunit (SQLite) | 3647 tests, 1 failure = known Windows `finfo` case (`QaStoriesVisibilityTest` "php as jpg"), 118 skipped |
| Backend `pint --test` | passed |
| Backend admin `tsc --noEmit` | exit 0 |
| Website vitest | 57 files, 700 passed, 5 skipped |
| Website `tsc -b` / eslint | exit 0 / 0 errors, 1 existing warning (`ContactUsPage.tsx` fast refresh) |
| Website build | production env guard refuses without production env (expected); throwaway build with `LUVZY_ALLOW_INCOMPLETE_BUILD=1` OK (773 kB main chunk) |
| Staging devices (APK with QA-02 + QA-07) | Call 31: Reconnecting on both, no caller `/end`, consistent billing. Earlier calls 13–27 results in the QA report |

## 7. Remaining blockers and risks

- Device re-test after the redeploy: chat push while backgrounded (QA-05), host "Earned so far" (QA-04), and B14 on a network that comes back within 15 s.
- Agora behaviour after a rejoin (leave reason, video views) is covered only by fakes.
- Production blockers from the previous audit remain owner decisions.

## Staging deployment recommendation

Deploy backend and app `develop` to staging (no migrations in this change set). Then: `php artisan config:cache`, `route:cache`, `queue:restart`, and install the new staging APK on both phones for the device re-tests above.
