# Play Console submission checklist (prepared without a Play Developer Account)

Prepared 2026-12-22. Docs only: no code was changed, no tests or builds were run, no secrets were read. Nothing here is submitted or approved. Every item marked NEEDS ACCOUNT can only be done once the owner has a Play Developer Account.

Status key:
- READY: the value is known and the code evidence supports it. The owner still enters it in Console.
- NEEDS OWNER INFO: a business value, URL, name or credential only the owner can supply.
- NEEDS ACCOUNT: can only be done inside Play Console.
- RISK: the implementation or policy reading may cause rejection; see the note.

Method note: policy text was fetched through WebFetch, which condenses pages. Quotes are as extracted. Console field names and limits that no fetched page confirmed are marked "(not confirmed by a fetched page)".

Payment and Play Billing: BLOCKED - OWNER RESERVED PAYMENT VERIFICATION. This checklist does not assess it. Items that touch payments (IAP declarations, Data safety payment rows, the referral purchase condition) are marked accordingly.

Key facts used throughout (verified in code):
- Package id: `com.luvzy.luvzy_app` is a placeholder. A release build fails unless `LUVZY_ANDROID_APPLICATION_ID` is set to an owner-approved id (`luvzy-app/android/app/build.gradle.kts:40`, `:115-117`).
- Version: `1.0.0+1`, so versionName 1.0.0 and versionCode 1 (`luvzy-app/pubspec.yaml:4`; `build.gradle.kts:45-46`).
- Release signing needs `android/key.properties` (`build.gradle.kts:11-17`, `:112-118`).
- Website legal routes: `/privacy-policy`, `/terms`, `/community-guidelines`, `/delete-account`, `/help`, `/contact-us` (`luvzy-website/src/app/App.tsx:288-289`, `:463-476`, `:511`). The public domain is NOT in the repos: NEEDS OWNER INFO.

---

## 1. App category and classification

| Console item | Value to enter | Evidence | Status | Source |
|---|---|---|---|---|
| App or game | App | Flutter app, `pubspec.yaml:1-3` | READY (NEEDS ACCOUNT to enter) | https://support.google.com/googleplay/android-developer/answer/9859152 |
| Category | Dating (owner decision, `owner-decisions.md` "Store category") | App text "VIDEO DATING" wording removed; hero is now "A PRIVATE SPACE TO CONNECT", `app_text.dart:1861` | READY. RISK: see section 2 and section 14 about the compensated-dating reading. | https://support.google.com/googleplay/android-developer/answer/16302250 |
| Dating declaration | Declare the app as a Dating app (this also brings Child Safety Standards into scope) | Core features: profiles, matches, chat, calls | NEEDS ACCOUNT | https://support.google.com/googleplay/android-developer/answer/16302250 ; https://support.google.com/googleplay/android-developer/answer/14747720 |
| Free or paid | Free (no paid download). In-app items: BLOCKED - OWNER RESERVED PAYMENT VERIFICATION | Release build has no in-app purchase path today (`owner-decisions.md` A1) | NEEDS OWNER INFO | https://support.google.com/googleplay/android-developer/answer/10281818 |
| Contains ads | No | No ads SDK found in `pubspec.yaml` or `build.gradle.kts` dependencies | READY (verify the merged manifest, section 8) | https://support.google.com/googleplay/android-developer/answer/9859152 |
| Tags | Choose Dating and Social tags only if Console offers them | n/a | NEEDS ACCOUNT | n/a |
| Contact details | Support email, website, phone | Not in repos | NEEDS OWNER INFO | n/a |
| Trader status | Declare trader details (name, address, phone, email) | `google-play-compliance.md` s.6: "Starting November 2026, developers must declare trader status" (answer/18100766); region scope unconfirmed | NEEDS OWNER INFO | https://support.google.com/googleplay/android-developer/answer/18100766 |

## 2. Audience, age restriction, Restrict Minor Access

| Console item | Value to enter | Evidence | Status | Source |
|---|---|---|---|---|
| Target audience | Select only the adult age band (18 and over). Do not select any group that includes children. | App text "For adults 18+" `app_text.dart:196`; Terms and Privacy Policy say 18+ (`privacy-policy.json:248`) | READY (NEEDS ACCOUNT) | https://support.google.com/googleplay/android-developer/answer/9893335 |
| Appeals to children | No. Do not use child-appealing imagery or terminology in the listing | Brand and UI are dark theme, adult tone | READY | https://support.google.com/googleplay/android-developer/answer/9893335 |
| Restrict Minor Access | Turn on. Dating is core functionality, so the policy requires "the Play Console functionality and tools to block minors" | Dating core; random calls also covered | NEEDS ACCOUNT | https://support.google.com/googleplay/android-developer/answer/16302250 ; https://support.google.com/googleplay/android-developer/answer/17036597 |
| In-app age gate (supporting) | Date of birth at sign-up, 18 to 110 years, India date, required unless config disables it | `ValidatesAdultBirthDate.php:16-50`; app picker `setup_page.dart:71-75`; consent checkbox `app_text.dart` `registrationFormAdultConsent` (line 2202) | READY. Self-declared only; keep `auth.registration_requires_date_of_birth` true in production. | https://support.google.com/googleplay/android-developer/answer/16302250 |
| Random chat | The random call feature is core-adjacent. The 15 Jul 2026 announcement adds requirements for random and anonymous chat (full text not retrieved) | Random call button `app_text.dart:1866`; Community Guidelines callout `community-guidelines.json:127` | RISK. Owner reads answers 17134731, 17122524 and 17122218 and the deadlines table before submission. | https://support.google.com/googleplay/android-developer/answer/17134731 |
| Age verification beyond self-declaration | No method is mandated by the fetched pages | n/a | NEEDS OWNER INFO | https://support.google.com/googleplay/android-developer/answer/18100766 |

## 3. Content rating (IARC) and target content

Guidance only. The rating authority decides; Play states ratings can differ by territory and can be overridden. The questionnaire must be accurate, and must be retaken when features change.

| Questionnaire topic | Suggested truthful answer (for the owner to confirm) | Evidence | Status |
|---|---|---|---|
| App category in questionnaire | Social or communication / dating | n/a | NEEDS ACCOUNT |
| Violence | None in the app | No violent content features found | NEEDS OWNER INFO |
| Sexuality or nudity | The app is a dating and social app; sexual content is prohibited in Community Guidelines (`community-guidelines.json:68`). Answer "no sexual content provided by the app" but "user-generated content can include suggestive material, moderated". | Story and profile moderation exists; operations not verified | RISK |
| Profanity | UGC chat can contain it; moderated and reportable | Report and block exist | NEEDS OWNER INFO |
| Controlled substances | None provided | n/a | NEEDS OWNER INFO |
| User interaction / UGC | Yes: users can chat, send media, post stories, call each other. Members can report and block | Chat `thread_page.dart`, stories `story_viewer_page.dart`, safety module `lib/modules/safety/` | READY |
| Shares location | No device location. City is typed by the user (`privacy-policy.json:134`) | No location permission in manifest | READY |
| Digital purchases | Yes (coins), once the owner enables a billing path | BLOCKED - OWNER RESERVED PAYMENT VERIFICATION | BLOCKED |
| Unrestricted internet access | No general browser. In-app legal pages come from the app's own server | n/a | NEEDS OWNER INFO |
| Expected rating (guidance, not a promise) | Likely an adult tier (18+ or "Mature 17+" equivalent). Play describes ESRB "ADULTS ONLY" as "Content suitable only for adults ages 18 and up" and notes other systems have 18+ tiers. | n/a | RISK |

Source: https://support.google.com/googleplay/android-developer/answer/9859455 and https://support.google.com/googleplay/android-developer/answer/9859655. Content-rating category questions were not listed on the fetched pages; the in-Console questionnaire is the authority.

## 4. Data safety

Policy facts (https://support.google.com/googleplay/android-developer/answer/10787469): developers are "solely responsible" for the declarations; the form must include data handled by third-party SDKs; a privacy policy is required; answer whether all data is encrypted in transit and whether users can request deletion. "Collect" means transmitting data off the device. "Share" means transferring data to a third party.

Sources of truth used: the privacy policy table (`resources/documents/privacy-policy.json:26-74`), dependencies (`pubspec.yaml:7-27`, `build.gradle.kts:97-110`), the manifest, and referral code.

Encryption in transit: Yes. The app enforces HTTPS in release builds (`luvzy-app/AGENTS.md` API access rules). NEEDS OWNER INFO to confirm the production TLS (the production VPS audit is still open, `owner-decisions.md` C).

Deletion: Yes. A user can request deletion in the app and on the web (section 5).

| Data type (Console label) | Collected | Shared | Purpose | Required or optional | Evidence | Status |
|---|---|---|---|---|---|---|
| Name or nickname (Personal info: Name) | Yes | Yes, visible to other members | App functionality, account management | Required | `privacy-policy.json:35`, `:104` | READY |
| Phone number (Personal info) | Yes | No (SMS provider processes it) | Account management, authentication | Required | `privacy-policy.json:35`; SMS OTP service | READY. NEEDS OWNER INFO: name the SMS provider in the privacy policy. |
| Email (Personal info) | Yes, if used | No | Account management | Optional | `privacy-policy.json:35` | NEEDS OWNER INFO |
| Date of birth (Personal info: Other) | Yes | No | Age eligibility (18+), account management | Required at sign-up | `ValidatesAdultBirthDate.php:42-50` | READY |
| Gender, relationship preferences, interests (Personal info / Sexual orientation only if collected) | Yes | Yes, partly visible to members | App functionality, personalization | Required for gender; others optional | `privacy-policy.json:40` | NEEDS OWNER INFO: confirm whether any field counts as "sexual orientation" in Console. |
| Approximate location (city typed by the user) | Yes as a profile field, not device location | Yes, visible to members | App functionality | Required for setup per `app_text.dart:1491` | `privacy-policy.json:134` | READY. Do not tick device Location. |
| Photos and videos (Photos and videos) | Yes (profile photos, story media) | Yes, to other members | App functionality | Optional/required per flow | `privacy-policy.json:45` | READY |
| Messages (Messages: Other in-app messages) | Yes | Yes, to the recipient | App functionality | Required for chat | `privacy-policy.json:45`, `:113` | READY |
| Voice or audio, video during calls (Audio files / Video) | Streamed through Agora, not stored by the app per the privacy policy wording ("If LUVZY offers call recording...") | Yes, with Agora as processor | App functionality | Required for calls | `privacy-policy.json:50`, `:114`; Agora `pubspec.yaml:18` | RISK. The privacy policy `reviewNote` at line 117 says recording practices are unverified. NEEDS OWNER INFO: do calls get recorded or moderated? Answer truthfully. |
| User IDs, device or other IDs (Device or other IDs) | Yes (account id, device/app identifiers, FCM installation id) | Yes (Firebase) | App functionality, fraud prevention, analytics | Required | `privacy-policy.json:60`; `AndroidManifest.xml:105-110` | READY |
| App interactions and diagnostics (App activity, App info and performance) | Yes (screens, crash logs, call quality data) | Yes (Agora quality data) | Analytics, app functionality, fraud prevention | Required | `privacy-policy.json:50`, `:60` | NEEDS OWNER INFO: list the crash or analytics tools actually used. |
| IP address | Yes | No | Security, fraud prevention | Required | `privacy-policy.json:60`, `:70` | READY (IP is collected at sign-up, per `RegistrationContext`) |
| Purchase history, payment info (Financial info) | Transaction references and payment status; payment credentials are handled by the payment partner | Shared with payment partner | App functionality, fraud prevention | Required to buy | `privacy-policy.json:55`, `:123` | BLOCKED - OWNER RESERVED PAYMENT VERIFICATION |
| Bank details for withdrawals (Financial info: Other financial info) | Collected by or for the payout partner for eligible hosts | Shared with payout partner | App functionality | Required for withdrawals | `privacy-policy.json:123-124`; withdrawals `app_text.dart:1714-1751` | NEEDS OWNER INFO: confirm who stores bank details. |
| Support requests and report evidence | Yes | No | App functionality, safety | Optional | `privacy-policy.json:65` | READY |
| Agreement records (terms version, time, IP, device) | Yes | No | Legal, fraud prevention | Required | `privacy-policy.json:70` | READY |
| Referral risk signals (hashed) | Yes, hashed with an HMAC key; the raw values are never stored. Kinds: device, UPI id (PAY_VPA), payer contact, payer email, sign-up network IP | No | Fraud prevention, security | Required internally | `config/referrals.php:17-23`; `ReferralRiskAssessor.php:12-41`; `UserRiskSignalRecorder`; `PaymentRiskSignalCollector` | RISK. The privacy policy does not mention referral or payment risk signals. Add them and answer "Device or other IDs" and "Financial info" for fraud prevention. |
| Contacts, SMS, call logs | Not collected. The app does not request `READ_CONTACTS`, `READ_SMS` or `READ_PHONE_STATE` (the last is removed explicitly, `AndroidManifest.xml:22`). SMS User Consent and the phone hint use Google Play services without an SMS permission (`build.gradle.kts:101-103`). | n/a | n/a | n/a | READY |
| Advertising ID | `owner-decisions.md` A5 lists an Advertising ID declaration. No ads SDK is in the direct dependencies. The merged manifest of a built AAB must be checked for `com.google.android.gms.permission.AD_ID`. | n/a | NEEDS ACCOUNT / verify after build |

SDK data (third-party code must be reflected, per the Data safety page):

| SDK | Version evidence | What it handles | Data safety treatment | Status |
|---|---|---|---|---|
| Agora RTC (`agora_rtc_engine`) | `pubspec.yaml:18` 6.6.4 | Live audio and video streams, device and network diagnostics, user and channel ids | Declare audio, video, device ids, app diagnostics, shared with Agora as service provider. Check Agora's published data guidance and the Play SDK Index. | RISK: owner confirms Agora's data terms |
| Firebase Cloud Messaging (`firebase-messaging`, BOM 35.2.0) | `build.gradle.kts:99-100`; installation id `AndroidManifest.xml:105-110` | Installation id and push tokens | Declare device or other IDs, shared with Google | READY |
| Google Play services auth and auth-api-phone | `build.gradle.kts:102-103` | Phone number hint, SMS User Consent | Phone number is already declared; Google processes the hint on device | READY |
| Razorpay Checkout (`razorpay_flutter` 1.4.7, Checkout 1.6.41 forced) | `pubspec.yaml:17`; `build.gradle.kts:107-110` | Payment details, device data, handled by Razorpay when checkout runs | The SDK is present in the app. Checkout is disabled in release builds (`.env.example:18` `LUVZY_RAZORPAY_CHECKOUT=false`; `AGENTS.md`). | BLOCKED - OWNER RESERVED PAYMENT VERIFICATION. Interpretation: declare it if the SDK ships, even when disabled; confirm with Razorpay's guidance. |
| Flutter plugins (`image_picker`, `permission_handler`, `video_player`, `flutter_secure_storage`, `web_socket_channel`, `dio`) | `pubspec.yaml:9-27` | On-device only, except network calls to LUVZY | No extra declarations expected | READY |

## 5. Privacy policy URL and account deletion URL

| Console item | Value | Evidence | Status | Source |
|---|---|---|---|---|
| Privacy policy URL | `https://<OWNER DOMAIN>/privacy-policy` | Route `luvzy-website/src/app/App.tsx:288`; content `resources/documents/privacy-policy.json` | NEEDS OWNER INFO (domain). RISK: the policy is marked `"draft": true` (`privacy-policy.json:8`) and has placeholders (lines 18, 117, 186, 225, 234, 258). | https://support.google.com/googleplay/android-developer/answer/10787469 |
| Account deletion URL | `https://<OWNER DOMAIN>/delete-account` | Route `App.tsx:465`, `:476`; page `DeleteAccountPage.tsx`; signed-in path `POST /account/deletion`, signed-out SMS OTP path `routes/api.php:23` and `WebsiteAccountDeletionController.php:20-52` | READY in code (end-to-end OTP not verified in this pass). NEEDS OWNER INFO (domain). | https://support.google.com/googleplay/android-developer/answer/13327111 |
| In-app deletion path | Profile, Delete account | `lib/modules/safety/delete_account/.../delete_account_page.dart`; route `routes/api/member.php:76` (throttle 5 per 60 minutes) | READY | https://support.google.com/googleplay/android-developer/answer/13327111 |
| Data safety deletion answers | "Users can request deletion: Yes"; enter the web URL; describe retention | FAQ says some records are kept for law and disputes (`faq.json:291`) | NEEDS ACCOUNT. RISK: the privacy policy `reviewNote` at line 225 still says the delete page and flow must be built; update the text because both exist now. | https://support.google.com/googleplay/android-developer/answer/13327111 |
| Terms URL | `https://<OWNER DOMAIN>/terms` | `App.tsx:289` | NEEDS OWNER INFO. Terms have placeholders (`terms-of-service.json:268`, `:310`, `:328`, `:344-362`). | https://support.google.com/googleplay/android-developer/answer/9876937 |

## 6. Child safety standards and contact

| Console item | Value | Evidence | Status | Source |
|---|---|---|---|---|
| Published standards URL | `https://<OWNER DOMAIN>/community-guidelines` (section "Zero tolerance: child sexual abuse and exploitation", id `child-safety`) | `community-guidelines.json:80-90`; route `App.tsx:464` | RISK. The page is marked "Draft - verify operations before publication" (`community-guidelines.json:4`) and still contains internal "before launch" callouts (lines 16, 90, 127, 140, 189, 214). The page must name the app or developer as listed on Play and load without error. | https://support.google.com/googleplay/android-developer/answer/14747720 |
| In-app mechanism | Certify in Console that users can report concerns in the app | Report and block on profile, chat, stories, calls: `lib/modules/safety/report/presentation/widgets/report_member_sheet.dart`, `block_member_sheet.dart`, `thread_page.dart`, `story_viewer_page.dart`, `call_peer_safety.dart`; safety center `safety_center_page.dart` | READY in code; NEEDS ACCOUNT to certify | https://support.google.com/googleplay/android-developer/answer/14747720 |
| CSAM point of contact | Name, role, email and phone of the person who can speak to CSAM prevention and compliance | None in repos | NEEDS OWNER INFO | https://support.google.com/googleplay/android-developer/answer/14747720 |
| CSAM handling process | Written process: remove content when actual knowledge, report to the competent authority (India counsel to confirm which) | Guidelines say content can be removed and reported (`community-guidelines.json:88`, `:199`); no operating procedure in repos | NEEDS OWNER INFO | https://support.google.com/googleplay/android-developer/answer/14747720 |
| Compliance with child safety laws | Self-certify | n/a | NEEDS ACCOUNT | https://support.google.com/googleplay/android-developer/answer/14594990 |

## 7. Full-screen intent

| Console item | Value | Evidence | Status | Source |
|---|---|---|---|---|
| Declaration | Core functionality is audio and video calls, so the permission is auto-granted. Answer that the app has calling as core functionality and uses the permission only for incoming-call screens. | `AndroidManifest.xml:16-18`; `IncomingCallRinger.kt:167` `.setFullScreenIntent(showIntent, true)`; settings shortcut `IncomingCallChannel.kt:105-118`; readiness check `CallReadinessProbe.kt:39` | READY in code; NEEDS ACCOUNT to submit | https://support.google.com/googleplay/android-developer/answer/13392821 ; https://support.google.com/googleplay/android-developer/answer/16558241 |
| Rule to respect | Policy: "auto-granted only for apps whose core function is setting alarms or handling calls"; "Don't use this permission for non-core or low-priority features" | Full-screen intent is only used for ringing calls | READY (interpretation) | https://support.google.com/googleplay/android-developer/answer/16558241 |
| Related: battery settings | The app never requests the battery-optimization exemption. It opens app details or the generic settings screen (`IncomingCallChannel.kt:120-135`), and the manifest has no `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS`. | `AndroidManifest.xml` (absent) | READY. Official guidance: https://developer.android.com/training/monitoring-device-state/doze-standby ("Google Play policies prohibit apps from requesting direct exemption ... unless the core function of the app is adversely affected"). Play-side policy wording was not found on a fetched Play page. | n/a |

## 8. Foreground service types and demo videos

Policy (https://support.google.com/googleplay/android-developer/answer/13392821): declare each foreground service type on the App content page with a description, the user impact if the task is deferred or interrupted, a demo video link, and a use case. Camera video must show "The user starting a camera capture or video streaming session." Microphone video must show "The user actively recording audio or giving voice commands."

Manifest evidence: `FOREGROUND_SERVICE`, `FOREGROUND_SERVICE_MICROPHONE`, `FOREGROUND_SERVICE_CAMERA` (`AndroidManifest.xml:11-13`); service `.CallForegroundService` with `foregroundServiceType="microphone|camera"` and `stopWithTask="false"` (`:84-88`). `FOREGROUND_SERVICE_MEDIA_PROJECTION` and Agora's screen-sharing service are removed (`:24`, `:76-83`). No other service type is declared.

| Type | Description to enter | User impact if interrupted | Status |
|---|---|---|---|
| Microphone | Keeps the microphone active during an ongoing call while the user switches apps or locks the screen. Started only after the user accepts or places a call. | The other participant stops hearing the user and the paid call is disrupted. | READY in code; NEEDS ACCOUNT to submit; video needed |
| Camera | Keeps the camera stream active during an ongoing video call while the app is in the background or in picture-in-picture. Started only on a video call the user started or accepted. | The video stream drops mid-call. | READY in code; NEEDS ACCOUNT to submit; video needed |

Demo-video script, microphone (about 60 seconds, screen recording on a physical Android 14+ device; use a test account, section 10):
1. Show the Home screen signed in. Tap "Start Random Call" or open a member and tap the audio call button.
2. Show the microphone permission prompt and tap Allow (shows the user starting audio).
3. Show the call connecting, the ongoing-call screen, and speak so the audio meter moves.
4. Press Home. Show the ongoing-call notification with its controls, proving the service runs in the background.
5. Return to the app and end the call. Show the notification disappearing.

Demo-video script, camera (about 60 seconds):
1. Open a member profile and tap the video call button.
2. Show the camera and microphone permission prompts and tap Allow.
3. Show the local video preview and the remote video once connected.
4. Press Home or enable picture-in-picture (`supportsPictureInPicture` is set, `AndroidManifest.xml:48`). Show the notification and the PiP window.
5. Return, end the call, and show the service stopping.

Do not record real personal data. Upload each video as a public or unlisted link as Console requires (not confirmed by the fetched page).

## 9. Permissions: justifications (every manifest permission)

The manifest below is the source manifest. A built AAB merges library permissions (Firebase, Play services, Razorpay, Agora). The merged manifest was not inspected in this pass: NEEDS ACCOUNT / build to verify.

| Permission | Manifest line | Justification | Runtime prompt | Status |
|---|---|---|---|---|
| `INTERNET` | `AndroidManifest.xml:4` | API, realtime socket, calls | none (normal) | READY |
| `ACCESS_NETWORK_STATE` | `:5` | Check connectivity before calls and sync | none | READY |
| `CAMERA` | `:7` | Video calls (camera stream) and taking profile or story photos | yes, requested only for video calls: `plugin_call_permissions.dart:31` | READY |
| `RECORD_AUDIO` | `:8` | Audio and video calls | yes: `plugin_call_permissions.dart:30` | READY |
| `MODIFY_AUDIO_SETTINGS` | `:9` | Audio routing (speaker, earpiece, headset) during calls | none | READY |
| `FOREGROUND_SERVICE` | `:11` | Required base permission for the call foreground service | none | READY |
| `FOREGROUND_SERVICE_MICROPHONE` | `:12` | Keep the call microphone alive in the background | none | READY, declaration and video needed |
| `FOREGROUND_SERVICE_CAMERA` | `:13` | Keep the call camera alive in the background | none | READY, declaration and video needed |
| `BLUETOOTH_CONNECT` | `:15` | Bluetooth headset audio routing (Android 12+); required by `agora_rtc_engine` | yes: `plugin_call_permissions.dart:19` | READY |
| `POST_NOTIFICATIONS` | `:17` | Messages, interests and incoming-call alerts | yes: `plugin_call_alerts_permission.dart:16` | READY |
| `USE_FULL_SCREEN_INTENT` | `:18` | Show the ring screen for incoming calls | special access; settings shortcut in app | READY, declaration needed |
| `VIBRATE` | `:19` | Ring vibration | none | READY |
| `BLUETOOTH` (max SDK 30) | `:23` | Legacy headset routing for Android 11 and below | none | READY |
| `READ_PHONE_STATE`, `FOREGROUND_SERVICE_MEDIA_PROJECTION`, `WRITE_EXTERNAL_STORAGE`, `READ_EXTERNAL_STORAGE` | `:22`, `:24-26` | Removed by `tools:node="remove"`: not requested | n/a | READY |
| `READ_MEDIA_IMAGES` / `READ_MEDIA_VIDEO` | not present | Photo access uses `image_picker` without broad media permissions | none | READY. Source on photo permissions: https://support.google.com/googleplay/android-developer/answer/14115180 |

Extra manifest declarations to describe: `allowBackup=false`, `allowAudioPlaybackCapture=false` (`:39-41`), custom scheme `luvzy://open` (deep link from the website call button, `:69-74`), `.LuvzyMessagingService` for FCM data messages (`:90-96`), camera `uses-feature` marked not required (`:27-34`). Policy on sensitive permissions (prominent disclosure and core-functionality test): https://support.google.com/googleplay/android-developer/answer/16558241 and https://support.google.com/googleplay/android-developer/answer/10144311.

Camera and microphone user-facing justification text for Console and reviewers: "Camera and microphone are used only during live audio or video calls between members, and the camera is also used to take a profile or story photo when the user chooses to. They are requested when the user starts or accepts a call, never in the background without a call."

Prominent-disclosure check: the earlier matrix says a permission explanation page exists (`google-play-compliance.md` s.6); verify on a device that it appears before the camera and microphone prompts. NEEDS ACCOUNT / device test.

## 10. Financial features declaration (host payouts)

| Console item | Value | Evidence | Status | Source |
|---|---|---|---|---|
| Declaration | The form lists categories including "Mobile payments and digital wallets", "Money transfer and wire services" and "Rewards, points, frequent flier miles, and other incentives". If no category applies, select "My app doesn't provide any financial features" and certify. | Hosts earn a share of coins and request INR withdrawals (`terms-of-service.json:124-127`; `app_text.dart:1714-1751`). Coins are "not legal tender, a bank deposit ... or a stored-value payment account" and are not redeemable by buyers (`terms-of-service.json:95`). Payouts are bank transfers handled by LUVZY and a payout partner. | OWNER DECISION. Interpretation: LUVZY is not a payments app or wallet for third parties, but host payouts and the referral coin reward touch the "incentives" and "payments" wording. The fetched Financial Services policy page (answer/9876821) does not address payouts to users. | https://support.google.com/googleplay/android-developer/answer/13849271 ; https://support.google.com/googleplay/android-developer/answer/9876821 |
| Recommendation | Ask Play Support in writing before selecting "none" if the owner wants certainty. Do not select a category that overstates what the app does. | n/a | NEEDS OWNER INFO | n/a |
| Tax and KYC | Terms review note: TDS, GST, payout KYC and age verification need legal review (`terms-of-service.json:268`) | n/a | NEEDS OWNER INFO | n/a |

## 11. App access and reviewer instructions

Policy (https://support.google.com/googleplay/android-developer/answer/15748846): give reviewers what they need to "log in and access all app functionality". Credentials must be "accessible at all times, reusable, and valid regardless of user location"; for apps that normally need OTP, "provide reusable login credentials that bypass these requirements"; instructions must be in English; "If the provided password expires, we may not be able to review your app and, therefore, the app may be rejected."

LUVZY signs in with a phone number and SMS OTP. A reviewer cannot receive an SMS, so the owner needs a reviewer path that does not depend on SMS. This is a gap, not a solution.

| Item | Plan | Status |
|---|---|---|
| Reviewer test accounts | Three accounts: (a) member (boy) with a coin balance, (b) host (girl) approved and online, (c) a second member for chat and call reception. Create them in a staging or production environment. | NEEDS OWNER INFO |
| Credentials | Phone number: OWNER INFO REQUIRED. OTP or password: OWNER INFO REQUIRED. Do not paste credentials into this repo, tickets or chat. Enter them only in the Console "App access" form. | OWNER INFO REQUIRED |
| OTP bypass | Provide a reusable code for the reviewer phone numbers. Whether the backend supports a fixed-OTP allowlist is NOT verified. Check the OTP service before promising it. Never enable a fixed OTP for real users. | NEEDS OWNER INFO / code check |
| Features behind access rules | Calls need coins and a host online (`CALLS_REQUIRE_RING_DEVICE=false` since 2026-12-21, per memory note). Chat needs an eligible pair. Stories are moderated before display. Give the reviewer pre-created content. | NEEDS OWNER INFO |
| Coin purchase | BLOCKED - OWNER RESERVED PAYMENT VERIFICATION. State in reviewer notes how reviewers can see or test coin purchase once the owner decides. | BLOCKED |
| Geo restrictions | The service is India-focused (INR, Indian phone numbers). Say so; provide credentials that work from any location. | NEEDS OWNER INFO |
| Referral program | Do not conceal it. See `referral-play-policy.md` for suggested reviewer-note wording. | READY |
| Reviewer note: random call | Explain the random call flow and the report and block controls. | READY (wording in section 12) |
| Account deletion test | Tell reviewers the deletion URL and say not to delete the reviewer accounts. | READY |

## 12. Store listing compliance (drafts)

Positioning: conversation and companionship. No "date", "girlfriend" or earning promises. No mention of the referral program. Features are not hidden: the listing must still state that members can chat, make paid audio and video calls to hosts, and that hosts can earn from calls. Do not misrepresent the product (https://support.google.com/googleplay/android-developer/answer/9888077 as cited in the earlier matrix).

Limits: the short description is 80 characters (confirmed by https://support.google.com/googleplay/android-developer/answer/9866151). The title and full-description limits were not confirmed by a fetched page: the usual Console limits are 30 and 4,000 characters; verify in the Console.

Metadata rule (https://support.google.com/googleplay/android-developer/answer/9898842): no deceptive claims, no "spammy keywords", no unattributed testimonials, no repetitive keywords, no inappropriate content such as profanity in the listing.

Draft title: `LUVZY` (or `LUVZY: Chat and Video Calls`, 28 characters).

Draft short description (79 characters): `A private space to meet people, chat and talk live. Adults 18+ only.`

Draft full description:

```
LUVZY is a private space for adults to connect through conversation.

Meet people, send messages, share stories and talk live over audio or video calls. Everything in LUVZY is for adults aged 18 and over.

What you can do
- Create a profile with your photos, interests and city.
- Discover and follow members, and send interests.
- Chat with members in private conversations.
- Share short stories that you can control.
- Make audio and video calls with hosts and other members.
- Try a random call to talk with someone new.

Hosts and paid features
Some members join as hosts. Members pay with in-app coins for chats and calls with hosts. Hosts receive a share of the coins members spend and can request a payout, under the Host Terms. A paid chat or call is paid time and conversation. It does not promise a relationship, a meeting or any particular response.

Safety
- LUVZY is for people aged 18 and over. We ask for your date of birth when you sign up.
- You can report or block any member from a profile, chat, story or call.
- Sexual content, harassment and any child sexual abuse or exploitation are prohibited. See our Community Guidelines.
- You can delete your account in the app or on our website.

Please read our Terms of Service and Privacy Policy before you sign up.
```

Listing checks:
- Do not describe it as "dating", "girlfriend", "earn money from chatting", "make cash by talking", or "instant income". The category is Dating by owner decision, which is a different thing from marketing wording.
- Do not name the referral program, refer-and-earn, or bonus coins for invitations.
- The sentence "Hosts receive a share of the coins ... and can request a payout" is deliberate. It is a plain statement of how the product works, not an earning promise: do not add figures or promises.
- Status: NEEDS OWNER INFO (owner reviews the drafts before any change ships, per owner decision A2).

Source for policy risk: https://support.google.com/googleplay/android-developer/answer/9878810.

## 13. Screenshots and promotional assets

Source: https://support.google.com/googleplay/android-developer/answer/9866151 (fetched 2026-12-22).

| Asset | Requirement | Status |
|---|---|---|
| App icon | 32-bit PNG with alpha, 512 x 512 px, max 1024 KB, one | NEEDS OWNER INFO (asset). Launcher icons exist via `flutter_launcher_icons` (`pubspec.yaml:35`); a store icon file was not checked. |
| Feature graphic | JPEG or 24-bit PNG, no alpha, 1024 x 500 px, one | NEEDS OWNER INFO |
| Phone screenshots | PNG or JPEG, max 8 MB each, each side 320 to 3,840 px, 9:16 or 16:9, max dimension at most 2.3 times the min; 2 to 8; for store recommendations, at least 4 at 1080 px minimum (portrait at least 1080 x 1920) | NEEDS OWNER INFO |
| Tablet and Chromebook screenshots | Each side 1,080 to 7,680 px, 16:9 or 9:16, minimum 4 (only if targeting those devices) | NEEDS OWNER INFO. Declare device targets deliberately. |
| Foldable screenshots | 3 to 8, each side 960 to 3,840 px | optional |
| Short description | 80 characters | drafted, section 12 |
| Preview video | One YouTube URL, public or unlisted, not age-restricted, embeddable, ads off, app visible in the first 10 seconds | optional |

Content rules for screenshots (owner checklist, interpretation of the metadata and sexual-content policies): use only synthetic or licensed people, no suggestive poses, no nudity, no minors, no visible real phone numbers, no "dating" or earnings claims, and no coin prices that contradict the Play pricing. Show the safety features (report and block) in at least one screenshot.

## 14. Technical release requirements

| Item | Requirement | Evidence | Status | Source |
|---|---|---|---|---|
| targetSdk | Target Android 16 (API 36) or higher for new apps and updates from Aug 31, 2026 (extension to Nov 1, 2026) | `build.gradle.kts:22`, `:44` compileSdk and targetSdk 36 | READY | https://support.google.com/googleplay/android-developer/answer/11926878 |
| 16 KB page sizes | Apps targeting Android 15 and higher must support 16 KB page sizes on 64-bit devices; "Starting February 1, 2027, if your app updates don't support 16 KB memory page sizes, you won't be able to release these updates." | AGP 8.7.3 (`settings.gradle.kts:21`, meets the 8.5.1 or higher note); app NDK r27 (`build.gradle.kts:23`); native libraries come from Agora 6.6.4, Flutter and Razorpay and were NOT checked; `useLegacyPackaging = true` (`:66`) compresses libraries | RISK. Check each `arm64-v8a` .so with APK Analyzer or `check_elf_alignment.sh` and `zipalign -c -P 16 -v 4`; test on a 16 KB emulator image. | https://developer.android.com/guide/practices/page-sizes |
| App bundle | New apps use Android App Bundles; legacy apps created before Aug 2021 may use APKs | New app, so AAB. Build with `flutter build appbundle --release` | NEEDS ACCOUNT / build (no build was run) | https://support.google.com/googleplay/android-developer/answer/9859348 |
| Application id | Final, permanent id. The current value is a placeholder that the release build rejects | `build.gradle.kts:115-117` | NEEDS OWNER INFO | https://support.google.com/googleplay/android-developer/answer/9842756 |
| Play App Signing | New apps are enrolled automatically with Google-generated keys. Sign each upload with an upload key (RSA 2048 bits or more). A lost upload key can be reset; a self-managed app signing key cannot. | `key.properties` is required for release (`build.gradle.kts:11-17`, `:112-118`); no keystore exists in the repos that was checked, and none was read | NEEDS OWNER INFO (create and back up the upload keystore) / NEEDS ACCOUNT (enrollment) | https://support.google.com/googleplay/android-developer/answer/9842756 |
| versionCode | A 32-bit integer that increases with every release; maximum 2,100,000,000 | currently 1 (`pubspec.yaml:4`) | READY. Bump `+N` for every upload. | https://support.google.com/googleplay/android-developer/answer/17367361 |
| `google-services.json` | Must match the final package id (Firebase) | Plugin applied at `build.gradle.kts:6`; file not read | NEEDS OWNER INFO | `owner-decisions.md` A5 |
| Production backend | `LUVZY_API_BASE_URL` must be HTTPS in release (the dev default is `http://10.0.2.2:8002`, `.env.example:5`) | `AGENTS.md` HTTPS enforcement in release | NEEDS OWNER INFO. The production VPS audit is still open (`owner-decisions.md` C). | n/a |
| Closed testing | Personal developer accounts created after 2023-11-13 need at least 12 testers opted in for 14 consecutive days before production | `owner-decisions.md` A5; `google-play-compliance.md` s.8 | NEEDS ACCOUNT | https://support.google.com/googleplay/android-developer/answer/14151465 |
| Developer verification | Starts in 2026 in selected countries, global in 2027; India is not in the first wave per the earlier matrix | `google-play-compliance.md` s.8 | NEEDS OWNER INFO | https://developer.android.com/developer-verification/guides |

## 15. Audit of the implementation against each declaration

Findings that would make a declaration wrong or risky if entered as-is:

1. Legal documents are drafts with placeholders (Privacy Policy, Terms, Community Guidelines). Child Safety published standards, the Data safety privacy link and the deletion retention disclosure all depend on final text. NON-COMPLIANT as shipped.
2. The privacy policy does not name Agora, Firebase, Razorpay or the SMS provider (`privacy-policy.json:160` `reviewNote`), and does not mention referral risk signals. The Data safety form must be accurate even if the policy is silent.
3. The privacy policy note at `:225` says the delete page does not exist; it does exist now. Text lags the product.
4. The referral program is not described in the Terms or Privacy Policy (grep of `resources/documents` found no "referral"). See `referral-play-policy.md`.
5. The reviewer cannot use SMS OTP. A reusable test credential path is not verified.
6. 16 KB alignment of Agora and other native libraries is unverified.
7. Call recording practice is unverified (`privacy-policy.json:117`). The Data safety answer for audio and video depends on it.
8. Random call feature may be covered by the July 2026 random and anonymous chat requirements, whose full text was not retrieved.
9. Wording slip from the earlier pass is resolved: `app_text.dart:1861` is now "A PRIVATE SPACE TO CONNECT". Legal text still uses the word "dating" (`privacy-policy.json:75` mentions "dating preferences", and the Terms say "a dating and social-connection service", `terms-of-service.json:14`). A full grep of app strings for "dating" was not completed beyond `app_text.dart`. The Terms wording is consistent with the Dating category but conflicts with the A2 listing wording if the store listing avoids "dating". Owner decides.
10. Payment and Play Billing: BLOCKED - OWNER RESERVED PAYMENT VERIFICATION.

## 16. Account-dependent actions (do these only after the account exists)

1. Create the app and set the final package id and defaults.
2. Enroll in Play App Signing and upload the first AAB to an internal or closed track.
3. Complete App content: privacy policy, app access, ads, content rating, target audience, Data safety, financial features, Dating declaration, Restrict Minor Access, Child Safety Standards, full-screen intent, foreground service types with videos.
4. Complete trader status and contact details.
5. Upload store listing text and assets.
6. Run closed testing if the account type requires it.
7. Do not submit for production review until the owner has read and accepted the NEEDS OWNER INFO and RISK items above.

Nothing in this checklist has been submitted or approved by Google.
