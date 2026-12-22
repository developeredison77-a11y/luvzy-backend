# LUVZY Phase 2 report: F referral, G incoming calls, H Android back, I APITxT

Date: 2026-12-20. All work is local and uncommitted. Nothing was pushed or deployed. No production config, secrets or live payments were touched. The dev DB `luvzy_db` was not migrated for F/G (needs permission).

Each module was implemented, then checked by an independent tester, a reviewer (plus security for F, G and I), fixed, re-tested, and given a final judge verdict. **All four judges returned PASS.** The cross-model "second opinion" (OpenCode) was blocked every time: models were unavailable or rate-limited. That gap is recorded per module.

Detailed file lists: scratchpad manifests `f-files.md`, `g-files.md`, `h-files.md` (session scratchpad) and the git diff of each repo.

## 1. Modified files (summary)

| Module | Backend | App (Flutter + Kotlin) | Website |
|---|---|---|---|
| F referral | 6 models, 15 services, 2 jobs, 1 command, API + admin controllers, admin pages, payment hook lines, registration, legal JSON | new `lib/modules/referrals/**`, registration field, profile/settings links | `ReferralsPage`, register field with `?ref=`, nav |
| G calls | `CalleeReachability`, new `RingDevicePresence`, presence/home/device controllers, push messages, essential notification policy, limiter, admin pages | native focus hand-off, ring deadline, readiness probe, battery settings intent; Dart lifecycle, checklist sheet, registrar fields, go-online 409 flow | blocked switch + `RingPhoneRequiredDialog` |
| H back | none | `AppBackHandler` (Flutter owns Back), exit hook during calls, notification taps during calls, go→push drill-downs, `UnsavedChangesGuard`, chat draft | member-profile Back fallback |
| I APITxT | report processor, send-log recorder, new stale sweep command, admin silence warning, owner guide | none | none |

## 2. Migrations (all additive, reversible)

- `2026_12_20_100001_create_referral_tables.php`: `referral_settings`, `referral_codes`, `referrals`, `referral_rewards`, `referral_events`, `user_risk_signals`.
- `2026_12_20_100002_add_referral_admin_permissions.php`: admin permission rows.
- `2026_12_20_200001_add_call_alert_columns_to_push_devices.php`: nullable `incoming_call_channel`, `full_screen_intent`.
- I needs no migration (the `delivery_failed_reason` column already existed).

## 3. API changes

- New `GET /referrals` (member summary, code, QR matrix, totals). Optional `referral_code` on app and website registration.
- `PATCH /home/presence` (app + website): a girl without a ring-capable phone gets `409 {message, code:"ring_device_required", reason}`. Going offline always works.
- `GET /home`: `profile.call_readiness {ready, reason}` for girls, `null` for boys.
- `POST /api/mobile/v1/devices`: optional `incoming_call_channel`, `full_screen_intent`.
- Push `call.incoming` adds `ring_expires_at_ms`; `call.cancel` is now HIGH priority.
- `/calls/incoming` has its own 90/min limiter instead of sharing `throttle:api`.
- Admin: referral pages and actions; essential flag on automatic notifications (422 when changing it); `callReadiness` on the user page; APITxT silence warning.

## 4. Services and jobs

- Referral: qualification, reward, reversal, risk assessor, signal recorders, attribution, code service, `EvaluateReferral` job (after commit, unique), daily `referrals:reconcile` at 03:30.
- Calls: `RingDevicePresence::reconcile()` (device post, FCM Unregistered) and `sweep()` (every 10 min via `presence:sweep-ended-sessions`).
- SMS: hourly `sms:expire-stale-delivery` (pending > 72 h → unknown).

## 5. Referral flow

1. A boy shares his code or link. A new boy enters it at sign-up only (boys only on both sides).
2. When the referred boy's paid Razorpay purchases reach ₹500 (amount paid, net of refunds; demo/test purchases excluded), the referrer gets **500 coins immediately, exactly once per referred boy**.
3. Risk signals (device, IP prefix, payer) can hold a reward for admin review. Admin can approve (eligibility re-checked), reject or reverse.

## 6. Ledger and reversal

- Credit key `referral-reward:{id}` (type `referral_reward`). Reversal key `referral-reward:{id}:reversal`. Unique keys make both idempotent.
- Reversal debits `min(coins, balance)`, records any shortfall and opens a case. Existing financial records are never edited.
- Lock order: code row, referral, reward, wallet. MySQL race tests: 7/7 pass.

## 7. Anti-fraud

- One reward per referred boy (unique DB constraints). Self-referral and code-attempt limits.
- HMAC-hashed device/IP/payer signals with caps (10 per device, 20 per kind). Fail-soft risk scoring.
- Refunds and disputes trigger reversal. Reward coins excluded from the payment anomaly check.
- Owner policy: no refunds on boys' payments (Terms + FAQ updated). Host withdrawals: eligible earnings only, ₹500 minimum unchanged, 7-day processing stated.

## 8. Call improvements (G)

- A girl is listed and callable only with a ring-capable Android phone: live token, notifications not denied, call channel not blocked, seen within 30 days. Switch: `CALLS_REQUIRE_RING_DEVICE` (default true; rollback = false + `config:cache`).
- Website girls cannot go online without such a phone. Admin cannot force them online either.
- Incoming-call push is essential: admin switches cannot silence it.
- Native ringing follows window focus (shade/app switcher), stops in-app audio when notifications are blocked, and respects the server ring deadline.
- A checklist covers notifications, full-screen, battery optimisation, Battery Saver and a Samsung tip. Unknown values never block. The copy never promises a guaranteed full-screen ring.
- No new permissions, no manifest changes, no battery-exemption request.

## 9. Navigation (H)

- Android 16 predictive back no longer exits the app: Flutter always owns Back.
- Pushed pages return to their parent. Shell tabs go to Home. Home needs a second Back within 2 s to exit.
- During a call, Back never hangs up: on the live page it minimises (PiP) or asks; while ringing it does nothing; on Home it reopens the call.
- A notification tap during a call no longer replaces the call screen. Shell destinations are skipped and full-screen ones are pushed on top.
- Discard prompts on Edit Profile, New support request and Create Story (system Back and in-page buttons). Chat drafts are kept for the session (keyed by account and chat; never a message that is still sending).
- Website profile Back stays on the site when opened from a direct link.

## 10. APITxT status (I)

- Code done: no-request-id rows become unknown, SMPP codes added, interim reports keep rows pending, 72 h sweep, admin silence warning (1 h grace).
- **Not configured (owner):** follow `docs/ai/latest-audit/apitxt-webhook-setup.md`:
  1. Generate a token.
  2. Set `APITXT_WEBHOOK_TOKEN` in production.
  3. Run `config:cache` and `queue:restart`.
  4. Register the callback `POST https://<api-domain>/api/v1/sms/apitxt/delivery-reports/<token>`.
  5. Mask the token in nginx logs.
- OTP stays valid for 5 minutes (not extended: a short lifetime limits guessing and interception). The owner must change the DLT template text from 10 to 5 minutes.

## 11. Security

- F: findings on reward-to-host-cash, unbounded signals and the signal key were fixed. The `REFERRAL_SIGNAL_KEY` deploy check was added.
- G: readiness fields are reported by the phone. Faking them only hurts the girl's own availability and self-corrects on the first push (documented in `decisions.md`). Device-id takeover requires the victim's FCM token, which is never exposed.
- I: webhook security is unchanged (token path, constant-time compare, limits). No secrets in code, docs or logs.

## 12. Play policy

- No new permissions. Full-screen intent is used for calls only, with a heads-up fallback; the Play Console declaration is still needed. No `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS`.
- The referral reward stays in-app with no link-out. The compensated-dating concern (A2) remains open with the owner.

## 13. Test results (run this session)

| Check | Result |
|---|---|
| Backend full suite (after G; I adds ~10) | 3196 tests, 1 known failure (QaStories "php as jpg", Defender artifact), 95 skipped |
| FinancialMySql (MySQL) | 94/94; referral race 7/7 |
| G flag-on legacy run | 117 failures, all fixture girls without devices (rule working); default suite runs flag off |
| I filtered (`ApiTxt\|SmsSendLog\|Otp\|Sms\|ExpireStale`) | 152 pass |
| Flutter analyze | clean |
| Flutter full suite (after H) | 2599 pass, 18 skipped, 0 failed |
| Android unit (Gradle) | 81 pass |
| Website | tsc clean, lint 0 errors, 672 vitest pass |
| Admin | tsc + build pass |

## 14. Manual and regression testing

**Not done.** The M05 had dropped wireless debugging. These are still needed:
- G device matrix rows 1-10: foreground, background and locked ringing; the shade; full-screen denied on Android 14+; Samsung battery behaviour; HIGH cancel under Doze.
- H matrix rows 1-13, with gesture and 3-button navigation.
- Website checks in a browser.
- Referral QR and share in the app and on the site.

## 15. Performance

- The reachability rule is one EXISTS subquery per list, with a constant query count (tested). The sweep is chunked with bounded queries.
- `/calls/incoming` polling is unchanged (owner kept the 3 s poll).
- The silence warning query runs only when reports are stale.

## 16. Blockers and owner actions

1. Approve migrating `luvzy_db` (3 new migrations) for phone and website testing.
2. Re-enable Wireless debugging on the M05 for the device matrices.
3. Production env:
   - `REFERRAL_SIGNAL_KEY` and `REFERRAL_SHARE_BASE_URL`;
   - `APITXT_WEBHOOK_TOKEN` and the callback registration;
   - a dedicated push queue worker;
   - a scheduler running `schedule:run`.
4. DLT template change to 5 minutes. Play full-screen intent declaration.
5. Commit and push only on your instruction (push = production deploy).

## Classification

| Item | Status |
|---|---|
| F reward, ledger, reversal, caps, risk, admin, API, app/web UI | Implemented and tested |
| F signal key, share URL, scheduler, admin caps | Implemented but not externally configured |
| F real payer signals, device/browser run | Implemented but not fully verified |
| F native share sheet, App Links, reward notification, referral section in Terms | Not implemented |
| G ring-device rule, 409, sweep/reconcile, essential push, HIGH cancel, ring deadline, limiter, website block, Dart checklist/registrar | Implemented and tested |
| G push worker, Play FSI declaration, production flag | Implemented but not externally configured |
| G focus hand-off, FSI-denied fallback, battery probes on device, Unregistered reconcile test | Implemented but not fully verified |
| H Flutter owns Back, drill-downs, guards, chat draft, call protection, website Back | Implemented and tested |
| H real Android 16 gesture, PiP notification tap | Implemented but not fully verified |
| I status handling, sweep, silence warning | Implemented and tested |
| I webhook token, callback URL, DLT wording, nginx masking | Implemented but not externally configured |
| Cross-model second opinion (all modules) | Not done: OpenCode unavailable |
