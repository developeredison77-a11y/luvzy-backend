# Google Play rejection simulation: LUVZY Android app

Audit date: 2026-12-23. Independent policy simulation. Docs only: no code, config or Play Console change was made, no secret or key file was read, nothing was submitted.

> **Branch note (2026-12-23):** Google Play Billing (Play Billing client, `channel_play_billing.dart`, `play_user_choice_billing.dart`) was parked on the local `feature/play-billing` branch by owner decision. It is not on `develop` or `main`, and staging does not ship it. Findings below that cite those files describe the parked work.

Approval is never guaranteed. Play review is partly manual and partly subjective. This file lowers known risk; it does not predict the outcome. Nothing here recommends hiding a feature.

Evidence labels: FACT = read in repo or on a fetched Google page this session. INTERPRETATION = my reading, not policy text. WebFetch condenses pages, so quotes are as extracted, not guaranteed word for word.

Blocked areas in this audit:
- Play Console items: BLOCKED - PLAY CONSOLE ACCESS REQUIRED.
- Payments: BLOCKED - OWNER RESERVED PAYMENT VERIFICATION. Payment is owner-reserved. This file classifies requirements only and proposes no implementation.

## 1. Sources fetched this session (2026-12-23)

| # | Policy | URL | Requirement set |
|---|---|---|---|
| S1 | Age-Restricted Content: minors, dating, random chat | https://support.google.com/googleplay/android-developer/answer/16302250 | Apps whose core function is dating/matchmaking, or randomly connecting users, are "required to use the Play Console functionality and tools to block minors". Incidental dating features need age-gating instead. No effective date on the page. |
| S2 | Policy announcement 15 Jul 2026 (anonymous/random chat) | https://support.google.com/googleplay/android-developer/answer/17134731 | Age-Restricted Content and Child Safety Standards policies have "new requirements and restrictions for anonymous chat and random chat apps". The page lists none; follow the linked policies. At least 30 days from 15 Jul 2026 to comply (so already due). |
| S3 | Policy announcement 15 Apr 2026 | https://support.google.com/googleplay/android-developer/answer/16926792 | Clarification: incidental dating apps need not use Restrict Minor Access but must age-gate. Does not change core-dating duty. |
| S4 | Sexual Content and Profanity, compensated dating | https://support.google.com/googleplay/android-developer/answer/9878810 | No apps that "promote or solicit sexual acts for compensation", including "compensated dating or sexual arrangements where one participant is expected or implied to provide money" (sugar dating). The page has no separate dating guidance. |
| S5 | Child Safety Standards | https://support.google.com/googleplay/android-developer/answer/14747720 | Scope: anonymous chat, random chat, and apps declared Social or Dating, whether or not adults-only. Needs published CSAE standards (globally accessible web page naming the app or developer, linked in Console), in-app feedback mechanism, CSAM handling, child-safety-law compliance, named point of contact. Non-compliance by the deadline may mean enforcement. |
| S6 | User Generated Content | https://support.google.com/googleplay/android-developer/answer/9876937 | Terms acceptance before UGC; in-app report and block; ongoing moderation; "safeguards to prevent in-app monetization from encouraging objectionable user behavior"; 1:1 features need in-app blocking. No live-streaming or dating text on the page. |
| S7 | Payments policy | https://support.google.com/googleplay/android-developer/answer/9858738 | Digital goods use Play billing unless section 3, 8 or 9 applies. No steering to other payment methods (s4). "In-app virtual currencies must only be used within the app or game title for which they were purchased" (s5). Pricing must match the Play interface (s6). Alternative billing in eligible regions (s8). Silent on payouts, tips, 1:1 services. |
| S8 | Payments FAQ | https://support.google.com/googleplay/android-developer/answer/10281818 | Virtual currency sold in-app needs Play billing. Tips skip billing only if 100% goes to the creator and nothing digital is unlocked. 1:1 paid service exemption only if "between two individuals" and "not available for replay afterwards". India: alternative billing alongside Play billing, fee 4 points lower. Payouts not covered. |
| S9 | User choice billing, India | https://support.google.com/googleplay/android-developer/answer/13306652 | Mobile/tablet India users; enroll in Console; certify PCI DSS and give a way to report fraudulent transactions; fee reduced by 4%; report authorized transactions "within 24 hours" via API. |
| S10 | Account deletion | https://support.google.com/googleplay/android-developer/answer/13327111 | In-app deletion path plus a web link that works without reinstalling the app and references the app or developer name. Retention must be disclosed (for example in the privacy policy). Data safety form has deletion questions. |
| S11 | Data safety | https://support.google.com/googleplay/android-developer/answer/10787469 | Form is required for closed, open and production tracks. Developer is "solely responsible" for accuracy, including SDK data. Inaccuracy can mean blocked updates or removal. |
| S12 | Target API level | https://support.google.com/googleplay/android-developer/answer/11926878 | New apps and updates must target Android 16 (API 36) from 31 Aug 2026; extension to 1 Nov 2026 has passed. |
| S13 | 16 KB page size | https://developer.android.com/guide/practices/page-sizes | Apps targeting API 35+ must support 16 KB pages on 64-bit devices. "Starting February 1, 2027, if your app updates don't support 16 KB memory page sizes, you won't be able to release these updates." AGP 8.5.1+ and NDK r28+ compile aligned by default. |
| S14 | Foreground service types, full-screen intent | https://support.google.com/googleplay/android-developer/answer/13392821 | Each FGS type needs Console description, user-impact text, use case and a demo video. Camera = background camera streaming (video chat). Microphone = background audio access. Phone call type = calling via cellular/VoIP/Telecom. Full-screen intent is default-granted only for apps whose core function is alarms or calls, with a Console declaration. |
| S15 | Closed testing | https://support.google.com/googleplay/android-developer/answer/14151465 | "minimum of 12 testers", opted in "continuously for at least 14 days", still 12 opted in when applying for production access. Applies to personal accounts (account-type scope taken from earlier audit doc, not shown on the fetched text). |
| S16 | Financial features declaration | https://support.google.com/googleplay/android-developer/answer/13849271 | Every published app must complete it. No "earn money" category; nearest are "Rewards, points ... incentives" and payments/wallets. Apps with none select "My app doesn't provide any financial features". |
| S17 | Content ratings | https://support.google.com/googleplay/android-developer/answer/9859455 | "Unrated apps may be removed from Google Play." Page is thin (accuracy and UGC not covered). |
| S18 | Deceptive behavior / misrepresentation | https://support.google.com/googleplay/android-developer/answer/9888077 | No "false or misleading information or claims"; no impersonation. Fake profiles and earning claims not named. |
| S19 | Web search: Agora and 16 KB | https://agoraio.zendesk.com/hc/en-us/articles/47794428446996-Resolving-Google-Play-16-KB-Memory-Page-Size-Warning-for-Flutter-Android-Apps (search result only, not fetched) and the `agora_rtc_engine` changelog on pub.dev | Agora Flutter SDK 6.5.0+ has 16 KB support; packaging can still trigger the Play warning; Agora suggests `useLegacyPackaging = false`. |

Reused from earlier audit docs, not re-fetched this session (treat as unverified today): reviewer access policy answer/15748846; trader status and Play Age Signals answer/18100766; Families policy; target-audience answer/16838200; restricted-permissions detail answer/14115180 (photo/video) and answer/9214102 (permissions overview, not fetched). Full text of the July 2026 random-chat rules was NOT retrievable from S2; read the linked Age-Restricted Content and Child Safety Standards pages in Play Console before submission.

Policy gaps: no Google page found that permits or forbids user-to-user cash-out of earnings, and no page that clears "pay per minute to talk to a stranger". Both stay owner and Play Support questions.

## 2. App facts used (all FACT unless noted)

- Manifest `luvzy-app/android/app/src/main/AndroidManifest.xml`: INTERNET, CAMERA, RECORD_AUDIO, MODIFY_AUDIO_SETTINGS, FOREGROUND_SERVICE (+MICROPHONE, +CAMERA), BLUETOOTH_CONNECT, POST_NOTIFICATIONS, USE_FULL_SCREEN_INTENT, VIBRATE. READ_PHONE_STATE, media-projection FGS and legacy storage permissions are removed with `tools:node="remove"`. `CallForegroundService` has `foregroundServiceType="microphone|camera"`. No `FOREGROUND_SERVICE_PHONE_CALL`, no `READ_MEDIA_*`, no contacts, location, or SMS permission. `allowBackup=false`.
- `android/app/build.gradle.kts`: compileSdk 36, targetSdk 36, minSdk 24, NDK 27.0.12077973, `useLegacyPackaging = true`, x86 libs excluded, 11 Agora extensions excluded. Release build refuses to run without `key.properties` and an owner-approved `LUVZY_ANDROID_APPLICATION_ID` (default `com.luvzy.luvzy_app` is rejected). AGP 8.7.3 (`settings.gradle.kts:21`), Kotlin 2.1.0, Gradle 8.12.
- Play Billing code exists in the working tree (memory note: uncommitted): `com.android.billingclient:billing:8.3.0` (`build.gradle.kts` dependencies), `lib/modules/wallet/data/services/channel_play_billing.dart`, `play_user_choice_billing.dart`; user choice billing flag `LUVZY_USER_CHOICE_BILLING` defaults false (`lib/core/config/app_env.dart:33,68`). The release manifest overlay `android/app/src/release/AndroidManifest.xml` removes Razorpay's NFC permission and deep-link activity, with the comment "Release builds never run Razorpay checkout from the app (Play billing only)". Razorpay Flutter plugin is still a dependency (`pubspec.yaml:17`). Whether purchase flows work end to end was NOT verified: payment is owner-reserved.
- Sign-up: date of birth plus 18+/Terms consent checkboxes (`lib/modules/auth/register/presentation/pages/register_page.dart:59,82,277,294`); server-side 18+ validation (`luvzy-backend/app/Http/Requests/Api/Concerns/ValidatesAdultBirthDate.php`, `RegisterCustomerRequest.php`, `CustomerRegistrationService.php:94`, config flag `REGISTRATION_REQUIRES_DOB`). Existing users are not gated (`owner-decisions.md`).
- Safety: report and block modules `lib/modules/safety/report`, `block`, `blocked`, `safety_center`; report entry points in chat, stories and live call (`live_call_sections.dart`, `active_call_bloc.dart`); `lib/modules/safety/delete_account`.
- Account deletion: in-app `routes/api/member.php:77`; website OTP deletion `routes/api.php:22-23` (owner decision A3). Not exercised in a browser in this audit.
- Random calls: `lib/modules/calls/random/`; boys start, hosts receive (`random_call_action.dart`).
- Legal JSON `luvzy-backend/resources/documents/*.json` still hold owner placeholders: `[OWNER INFORMATION REQUIRED` or `[INSERT` hit counts: privacy 12, terms 8, community guidelines 3, faq 0 (grep this session). `release-blockers-2026-12-22.md` states they must not go live until filled.
- Business model (from docs): boys buy coins; hosts (girls only) earn a plan percentage per chat pack, call minute and gift and withdraw INR (min Rs 500, manual admin approval); random calls; Spotlight; referral 500 bonus coins, admin-approved since 2026-12-23. Store category decision: Dating, with dating declaration (`owner-decisions.md`).

## 3. Monetized feature classification

Payment verification for every row is BLOCKED - OWNER RESERVED PAYMENT VERIFICATION. The "Play billing needed?" column is requirement classification only.

| Feature | What is sold or paid | Digital good or service? | Play billing needed? | Policy basis | Note |
|---|---|---|---|---|---|
| Coin purchases | Virtual currency | Digital item (virtual currency) | Yes, or India user choice billing shown beside Play billing (enrolled). Razorpay-only in the Android app is not allowed. | S7 s2, s5; S8; S9 | Shared wallet with website: coins bought on the web and spent in the app is an open question under S7 s5 ("only be used within the app ... for which they were purchased"). Ask Play Support in writing. |
| Paid chat (chat packs) | Coins spent on messages | In-app functionality paid with virtual currency | Covered by the coin purchase classification; no separate cash payment in-app | S7 s2 | Possible 1:1 service argument is unproven for coin-mediated payment (S8 exemption has two conditions; commission and coin instrument not addressed). |
| Audio and video calls | Coins per minute | 1:1 live service, paid with coins | Unclear. S8 exemption needs "between two individuals" and "not available for replay afterwards" (no recording: owner must confirm, see F-12). Coins as instrument still need billing at purchase. | S8 | Ask Play Support in writing. Do not rely on the exemption alone. |
| Random calls | Same coins per minute | Same as calls | Same as calls | S8, S1, S2, S5 | Also triggers random-chat age and child-safety rules. |
| Spotlight | Coins or money for profile promotion | In-app functionality / boost | Yes if sold for money; if bought with coins it falls under the coin classification | S7 s2 | Owner decision: boys-only calendar. Confirm whether Spotlight is paid with coins or with money. |
| Host plans | Plan changes commission %, tier by withdrawals | Platform commercial term for hosts, not a consumer digital good | Probably no purchase by the host (plan eligibility is by withdrawals, per memory note). If a host ever pays money for a plan, it needs billing. | S7 s2 | Verify no host payment exists. |
| Virtual gifts | Coins spent, host gets a plan share (not 100%) | Digital item | Yes via coin classification. Tips exemption fails: not 100% to creator and gifts are not purely non-digital. | S8 (tips) | 50 gifts per call cap, 100-coin reserve. |
| Host earnings and withdrawals | Coins converted to INR bank payout | Payout of earned money, not a consumer purchase | Not a Play billing item. No Google policy found on payouts. Treat as owner and Play Support question; also Financial features declaration (F-09). | S16; S8 silent | Referral holds, fraud controls and manual approval reduce abuse, not policy risk. |
| Referral bonus coins | 500 free coins to referrer | Earned virtual currency | Not purchased, so billing not triggered; Play does not address referral rewards in the fetched pages | S8 ("points earned or awarded" need no billing) | Reviewers should be told (`referral-play-policy.md`). |

## 4. Findings

Severity: Critical = near-certain block of release or removal; High = likely rejection; Medium = possible rejection or must-fix declaration; Low = hygiene.
Likelihood: High / Medium / Low, my judgment, not a prediction.

### F-01. Compensated-dating appearance of the host-earnings model
- Feature: paid chat and calls, host earnings, withdrawals, gifts, random calls, Dating category.
- Policy: Sexual Content and Profanity / compensated dating (S4). Also UGC monetization safeguards (S6).
- Evidence: model facts above; `owner-decisions.md` A2; `google-play-compliance.md` s4; the Terms still describe "a dating and social-connection service" (`terms-of-service.json:14`, per `play-console-submission-checklist.md` s15 item 9); privacy policy mentions "dating preferences" (`privacy-policy.json:75`). Declaring Dating (owner decision) makes the dating pattern explicit to a reviewer. Home hero already changed to "A PRIVATE SPACE TO CONNECT".
- Severity: Critical (impact), because no source clears the model and the test is "appear to promote or solicit".
- Rejection likelihood: Medium to High; subjective. Female-only earners, male-only payers, per-minute pay and withdrawable cash match the "money ... one participant is expected or implied to provide" wording in S4. INTERPRETATION: S4's prohibition targets sexual acts, so non-sexual paid conversation is not named; that lowers but does not remove risk.
- Business impact: rejection or later removal ends the product; the model is the revenue.
- Compliant solution (no hiding): neutral conversation and companionship wording in listing, app and legal text consistently (A2 approved; a2-copy-review.md); strict nudity, solicitation and contact-sharing moderation, including calls; verified real hosts and transparent prices and payout rules; keep random call secondary; ask Play Support in writing for a position before launch; disclose the earning model plainly rather than omit it.
- Owner approval needed: Yes (listing and legal wording, written Play inquiry, whether to proceed if Google objects).
- Status: OWNER APPROVAL REQUIRED.

### F-02. Coin purchases: Play billing and user choice billing
- Feature: coin purchases (and gifts, chat, calls, Spotlight bought with coins).
- Policy: S7 s2, s4, s5; S8; S9.
- Evidence: Play Billing client 8.3.0 and Flutter channel code present (uncommitted); `LUVZY_USER_CHOICE_BILLING` default false; release overlay removes Razorpay NFC/deeplink; Razorpay plugin still in `pubspec.yaml:17`. A1 decision: Play Billing and Razorpay side by side (user choice, India), Razorpay in TEST mode.
- Severity: Critical until verified.
- Rejection likelihood: High if any in-app Razorpay-only path, web link, or price text appears without enrolled user choice billing; Low to Medium if Play Billing or enrolled user choice billing is correctly shown.
- Business impact: Play fee (S9 gives 4 points off on alternative billing); server verification, refunds and voided purchases needed.
- Compliant solution (classification only): sell coin packs through Play Billing or enrolled user choice billing in India; no steering to the website or UPI from the release app; in-app price equal to Play interface price (S7 s6). Implementation is owner-reserved.
- Owner approval needed: Yes (A1 already recorded; Console enrollment and exact prices are owner actions).
- Status: BLOCKED - OWNER RESERVED PAYMENT VERIFICATION.

### F-03. Shared wallet: coins bought on the website, spent in the app
- Policy: S7 s5.
- Evidence: one wallet across website and app (`owner-decisions.md` A1).
- Severity: High.
- Rejection likelihood: Medium. INTERPRETATION: a reviewer or later audit could read web-bought coins used in-app as outside "only be used within the app ... for which they were purchased". Google text does not say whether web and app of one service count as one title.
- Business impact: could force separate wallets or block web purchases for app users.
- Compliant solution: get Play Support's written answer; options include app-only coin pools, or keeping the web purchase unmentioned in the app (never steering).
- Owner approval needed: Yes.
- Status: BLOCKED - OWNER RESERVED PAYMENT VERIFICATION.

### F-04. Gifts and 1:1 paid calls under tips and 1:1 exemptions
- Policy: S8.
- Evidence: gift share = host plan % (not 100%), calls billed in coins.
- Severity: Medium.
- Rejection likelihood: Medium. The tip exemption fails by design (not 100% to creator). The 1:1 exemption does not clearly cover coin-mediated purchases.
- Business impact: all consumption is only safe if coin purchase itself uses Play billing.
- Compliant solution: rely on coin purchase via Play billing; do not claim an exemption in Console unless Play Support confirms in writing.
- Owner approval needed: Yes.
- Status: BLOCKED - OWNER RESERVED PAYMENT VERIFICATION.

### F-05. Child Safety Standards: published standards page not final
- Policy: S5.
- Evidence: community guidelines hold 3 placeholder markers; `play-console-submission-checklist.md` s6 notes draft banner and "before launch" callouts (the 2026-12-22 rewrite removed the draft banner, markers remain); CSAM contact and operating procedure not in repos.
- Severity: High.
- Rejection likelihood: High if the URL shows placeholders, is unreachable, or does not name the app or developer.
- Business impact: Dating is in scope regardless of adults-only (S5), so the self-certification is blocking.
- Compliant solution: fill placeholders, publish a globally accessible CSAE page naming the app or developer (`/community-guidelines` section `child-safety`), name a point of contact, document CSAM takedown and regional-authority reporting.
- Owner approval needed: Yes (contact person, counsel for India reporting route).
- Status: FAIL (owner information missing). Console certification: BLOCKED - PLAY CONSOLE ACCESS REQUIRED.

### F-06. In-app child-safety feedback and UGC report/block
- Policy: S5, S6.
- Evidence: report and block in profile, chat, stories, live call (`lib/modules/safety/**`, `live_call_sections.dart`); safety center.
- Severity: Low (positive).
- Rejection likelihood: Low if it works for a reviewer. NOT TESTED on a device in this audit.
- Solution: run a reviewer walk-through on a real build; add reviewer notes naming where Report and Block live.
- Owner approval needed: No.
- Status: NOT TESTED.

### F-07. Restrict Minor Access, target audience, random-chat rules
- Policy: S1, S2, S3, S5; Families (earlier audit).
- Evidence: Dating declared; DOB and 18+ at sign-up with server check; random calls exist; S2 new rules unread.
- Severity: High.
- Rejection likelihood: Medium. Self-declared DOB is weak age assurance, and existing users are not gated. Random call plus dating plus Dating category stacks the minor-access rules (S1 covers both).
- Business impact: Restrict Minor Access limits distribution to adults; fine for the product. Wrong target-audience declaration is itself a violation.
- Compliant solution: turn on Restrict Minor Access; target 18+ only; read the July 2026 random-chat requirements in Console; consider Play Age Signals (owner choice, no method mandated); keep random calls reportable and moderated.
- Owner approval needed: Yes (age assurance method).
- Status: BLOCKED - PLAY CONSOLE ACCESS REQUIRED; Console text on random chat NOT TESTED.

### F-08. Account deletion: web link and retention disclosure
- Policy: S10.
- Evidence: in-app deletion and OTP web deletion routes exist (`routes/api/member.php:77`, `routes/api.php:22-23`); website page not browser-tested here; privacy policy retention text has placeholders (12 markers in privacy JSON) and an older note said the page did not exist.
- Severity: High.
- Rejection likelihood: Medium (works only if the page names the app/developer, works signed out, and retention is disclosed). Closed accounts keep records (ledger), which must be stated.
- Solution: verify the web flow end to end on the production domain; give Console the final URL; state retained data and reasons in the privacy policy; complete Data safety deletion questions.
- Owner approval needed: Yes (retention periods, whether data is erased or de-identified).
- Status: NOT TESTED (end to end), Console entry BLOCKED - PLAY CONSOLE ACCESS REQUIRED.

### F-09. Financial features declaration
- Policy: S16.
- Evidence: hosts withdraw INR; referral bonus coins; `play-console-submission-checklist.md` s10 flags owner decision.
- Severity: Medium.
- Rejection likelihood: Medium if "none" is declared and a reviewer sees cash-out; also risky to overclaim a payments or wallet category.
- Solution: pick the declaration honestly; ask Play Support in writing; keep Terms statement that coins are not legal tender or a stored-value account.
- Owner approval needed: Yes.
- Status: OWNER APPROVAL REQUIRED; Console submission BLOCKED - PLAY CONSOLE ACCESS REQUIRED.

### F-10. Data safety form and privacy policy accuracy
- Policy: S11.
- Evidence: data types in `play-console-submission-checklist.md` s4; privacy policy placeholders (12); earlier audit noted SDKs (Agora, Firebase, Razorpay, SMS provider) not named and call recording practice unconfirmed (`privacy-policy.json:117`); the 2026-12-22 rewrite status for those lines was not re-verified here.
- Severity: High.
- Rejection likelihood: Medium to High if the form or policy contradicts runtime behavior (camera, microphone, phone, DOB, photos, messages, device ids, payment metadata, fraud signals, payout fingerprints, referral risk signals).
- Solution: reconcile the form with code and SDK guidance; name processors in the policy; confirm no call recording.
- Owner approval needed: Yes (facts only the owner has: retention, locations, recording).
- Status: FAIL (policy text has owner placeholders). Form: BLOCKED - PLAY CONSOLE ACCESS REQUIRED.

### F-11. Legal pages contain `[OWNER INFORMATION REQUIRED ...]` placeholders
- Policy: S5, S6 (terms accepted before UGC), S10, S11 (privacy policy link).
- Evidence: grep counts above; `release-blockers-2026-12-22.md` section E says they must not go live as is.
- Severity: Critical for submission (a store-linked policy with placeholders is an easy manual rejection reason).
- Rejection likelihood: High if submitted as is.
- Solution: owner fills the 22 items in `legal-documents-2026-12-22.md`; legal review.
- Owner approval needed: Yes.
- Status: FAIL.

### F-12. Call recording and the 1:1 exemption
- Policy: S8 ("not available for replay afterwards"), S11.
- Evidence: no cloud recording code found in `app` or `config` (grep returned only the Agora analytics client); `privacy-policy.json:117` flagged as unconfirmed earlier.
- Severity: Medium.
- Rejection likelihood: Low if no recording; the policy statement and Data safety must say so.
- Solution: owner confirms "no recording" and the privacy policy states it.
- Owner approval needed: Yes (confirmation).
- Status: OWNER APPROVAL REQUIRED.

### F-13. Foreground service types and full-screen intent declarations
- Policy: S14.
- Evidence: `CallForegroundService` type `microphone|camera`; permissions FOREGROUND_SERVICE_MICROPHONE and _CAMERA; `USE_FULL_SCREEN_INTENT`; no phone-call FGS type (Telecom/ConnectionService not used). No demo video exists in repos.
- Severity: Medium.
- Rejection likelihood: Medium if videos are missing or do not show the trigger flow. A VoIP calling app fits the full-screen intent core exception.
- Solution: record demo videos for camera and microphone showing a started call and backgrounding; describe user impact if interrupted; declare full-screen intent as a calling app.
- Owner approval needed: No (owner records the videos and fills Console).
- Status: BLOCKED - PLAY CONSOLE ACCESS REQUIRED.

### F-14. Target API and Android build readiness
- Policy: S12.
- Evidence: targetSdk 36, compileSdk 36 (`build.gradle.kts`).
- Severity: Low.
- Rejection likelihood: Low for targetSdk. No AAB was built this session; release signing, final package id (`LUVZY_ANDROID_APPLICATION_ID`), upload keystore and `google-services.json` for the final package are owner items.
- Solution: build the AAB with `flutter build appbundle --release` after owner supplies the items.
- Owner approval needed: Yes (package id is permanent; memory note records in.luvzy.app chosen 2026-12-22, confirm).
- Status: targetSdk PASS (by reading config); AAB NOT TESTED.

### F-15. 16 KB page size
- Policy: S13, S19.
- Evidence: AGP 8.7.3 (above 8.5.1), NDK r27 (below r28), `useLegacyPackaging = true` (compressed libs, so zip alignment is not required but ELF alignment still is), `agora_rtc_engine 6.6.4` (above Agora's 6.5.x 16 KB entries), Flutter engine, Razorpay and Google Play services native libs not checked.
- Severity: High after 1 Feb 2027 (hard block on updates); Medium for first release now (Play Console warning).
- Rejection likelihood: Medium until measured.
- Solution: run `zipalign -c -P 16 -v 4`, `check_elf_alignment.sh` and APK Analyzer on the built release APK and AAB; test on a 16 KB emulator image; follow Agora's guidance if Play flags it (Agora suggests `useLegacyPackaging = false`, a packaging change; test APK size impact). No change made here.
- Owner approval needed: No.
- Status: NOT TESTED.

### F-16. Closed testing for a new personal account and production access
- Policy: S15.
- Evidence: account type and creation date unknown (`owner-decisions.md` A5 lists it as conditional).
- Severity: High for schedule (14-day minimum).
- Rejection likelihood: Not a rejection; production access can be refused if engagement is weak.
- Solution: if the account is personal and created after 13 Nov 2023, recruit at least 12 testers for 14 consecutive days (all must stay opted in at application). Organization accounts are not described as exempt in the fetched text; verify in Console.
- Owner approval needed: Yes (account facts).
- Status: BLOCKED - PLAY CONSOLE ACCESS REQUIRED.

### F-17. Reviewer access (SMS OTP login)
- Policy: App access (answer/15748846, from earlier audit).
- Evidence: production has no demo OTP (`release-blockers-2026-12-22.md` D4). Reviewers cannot receive Indian SMS.
- Severity: High.
- Rejection likelihood: High ("we may not be able to review your app").
- Solution: owner-approved reusable reviewer credential path, valid from any location, plus pre-created boy, host and second-member accounts with coins and an online host; English instructions; reviewer note explaining random call, referral program, report and block, deletion URL. This is a security trade-off.
- Owner approval needed: Yes.
- Status: BLOCKED - PLAY CONSOLE ACCESS REQUIRED (entry) and OWNER APPROVAL REQUIRED (design).

### F-18. Content rating questionnaire
- Policy: S17.
- Evidence: UGC, user interaction, in-app chat, purchases, sexual themes possible; expected adult tier per earlier audit (guidance, not a promise).
- Severity: Medium.
- Rejection likelihood: Low to Medium if answers are accurate; inaccurate answers risk removal.
- Solution: answer truthfully including UGC, user interaction and digital purchases.
- Owner approval needed: Yes (owner submits).
- Status: BLOCKED - PLAY CONSOLE ACCESS REQUIRED.

### F-19. Store listing and in-app wording
- Policy: S4, S18.
- Evidence: A2 approved wording changes; `play-store-listing-2026-12-22.md` and `a2-copy-review.md` hold drafts. Hero line already neutral. Legal documents still use "dating" in places.
- Severity: Medium.
- Rejection likelihood: Medium if listing says "date", "girlfriend", "earn money", or implies companionship for pay; also if listing and Dating category contradict.
- Solution: align listing, Console category, in-app copy and legal text; state pricing and payout facts plainly; do not describe hosts as anything the product cannot show; no earning promises.
- Owner approval needed: Yes.
- Status: OWNER APPROVAL REQUIRED.

### F-20. Moderation of profile photos, stories and calls
- Policy: S6, S4.
- Evidence: story approval exists (`app/Http/Controllers/Admin/StoryController.php`, `PruneExpiredWebsiteStories.php`); profile image controller exists; live-call moderation capacity is operational, not visible in repos.
- Severity: High (policy exposure grows with a paid-attention model, S6 monetization safeguards).
- Rejection likelihood: Medium on review; higher after launch if reports show nudity or solicitation.
- Solution: documented moderation SLA, call-report triage, ban process, repeat-offender handling; reviewer note describing it.
- Owner approval needed: Yes (operations staffing).
- Status: NOT TESTED.

### F-21. Referral bonus coins
- Policy: S8 (awarded points need no billing), S18, financial features (F-09); referral policy review in `referral-play-policy.md`.
- Evidence: admin approval before the 500 coins credit since 2026-12-23; Razorpay-only purchases count toward the Rs 500 threshold today.
- Severity: Low to Medium.
- Rejection likelihood: Low; Play pages fetched do not regulate referral rewards. If Play Billing purchases do not count toward the threshold, the program may look broken to a reviewer.
- Solution: tell reviewers; keep out of the listing (per referral-play-policy.md); describe it in the Terms (earlier audit found it missing from legal text; the 2026-12-22 rewrite added a Referral Policy section).
- Owner approval needed: Yes (how Play purchases count).
- Status: OWNER APPROVAL REQUIRED.

### F-22. Developer verification and trader status
- Policy: earlier audit (answer/18100766, developer.android.com/developer-verification/guides); not re-fetched.
- Evidence: owner account unknown.
- Severity: Low to Medium.
- Status: BLOCKED - PLAY CONSOLE ACCESS REQUIRED.

## 5. Nine verdicts

| # | Area | Verdict | Reason |
|---|---|---|---|
| 1 | Android technical readiness | NOT TESTED | targetSdk 36 and permission hygiene read correctly; no AAB built, 16 KB alignment unmeasured (F-15), final package id and keystore pending (F-14). |
| 2 | Policy compliance | OWNER APPROVAL REQUIRED | Several decisions open (F-01, F-03, F-09, F-19, F-20); no confirmed violation in code, but legal text is incomplete (F-11). |
| 3 | Dating business-model compliance | OWNER APPROVAL REQUIRED | No Google source clears paid 1:1 conversation with withdrawable earnings; written Play Support position recommended (F-01). |
| 4 | Child safety | FAIL | Published standards page and CSAM contact/procedure incomplete (F-05); in-app report/block present but NOT TESTED on device (F-06). Console certification: BLOCKED - PLAY CONSOLE ACCESS REQUIRED. |
| 5 | Privacy and data safety | FAIL | Privacy policy and deletion retention text carry placeholders (F-08, F-10, F-11). Form: BLOCKED - PLAY CONSOLE ACCESS REQUIRED. |
| 6 | Payment policy | BLOCKED - OWNER RESERVED PAYMENT VERIFICATION | Classification in section 3; Play Billing code exists but was not verified (F-02 to F-04). |
| 7 | Play Console readiness | BLOCKED - PLAY CONSOLE ACCESS REQUIRED | All declarations, listing, App access, FGS videos, Data safety, rating (F-13, F-16 to F-18, F-22). |
| 8 | Production access eligibility | BLOCKED - PLAY CONSOLE ACCESS REQUIRED | Depends on account type; 12 testers for 14 days may apply (F-16). |
| 9 | Overall submission readiness | FAIL | Not ready: placeholders in legal text, open owner decisions, no reviewer login path, payment and Console work blocked. This is not a prediction of approval. |

## 6. Ranked top risks

1. F-01 compensated-dating appearance.
2. F-11 placeholders in public legal pages.
3. F-02 / F-03 coin purchases and shared wallet (payment, BLOCKED).
4. F-17 reviewer cannot log in (SMS OTP).
5. F-05 child safety standards page, contact, CSAM process.
6. F-10 Data safety and privacy policy accuracy.
7. F-08 deletion web link and retention disclosure.
8. F-07 minor access, 18+ and random chat rules.
9. F-15 16 KB alignment (hard block for updates from 1 Feb 2027).
10. F-20 moderation capacity.

## 7. What was not verified

- No real device, emulator, AAB, 16 KB test, or Play pre-launch report in this audit.
- Payment flows, user choice billing, voided purchases: owner-reserved, not tested.
- The July 2026 random-chat requirement text, trader-status scope, Play Age Signals and photo-permission pages were not read this session.
- Web account-deletion flow was not run in a browser here.
- Closed-testing scope (personal vs organization accounts) is not shown on the fetched page text.
- Play Console state (account type, declarations, existing app) is unknown.
