# Legal and Play compliance: open items (internal)

Internal tracker. Not a public document. Last updated 29 December 2026.

Every legal document stays a draft (`meta.draft` in the Privacy Policy, the draft notice on the website) until the
owner supplies the values below and a lawyer approves the text. Never fill a value with invented or sample details.

## 1. Owner values (env, `config/legal.php`)

An empty value renders as "To be provided by LUVZY before launch" on the public pages. Keys are listed, empty, in
`.env.example`. Places are given as section ids (the `id` field in `resources/documents/*.json`).

| Env key | Used in | Who supplies |
|---|---|---|
| `LEGAL_OPERATOR_NAME` | Privacy meta, `who-we-are`; Terms `agreement` | Owner: legal entity name |
| `LEGAL_REGISTERED_ADDRESS` | Privacy meta, `who-we-are`, `contact`; Terms `agreement`, `contact` | Owner |
| `LEGAL_SUPPORT_EMAIL` | Terms `intellectual-property`, `governing-law`, `contact`; Guidelines `appeals`, `updates-and-contact` | Owner |
| `LEGAL_PRIVACY_EMAIL` | Privacy meta, `contact`; Terms `contact` | Owner |
| `LEGAL_GRIEVANCE_OFFICER_NAME` / `_EMAIL` | Privacy `contact`; Terms `contact` | Owner, lawyer confirms the IT Rules 2021 duties |
| `LEGAL_CHILD_SAFETY_CONTACT_NAME` / `_EMAIL` | Child Safety `reporting`, `contact`; Guidelines `child-safety`, `updates-and-contact` | Owner: a real, named person who can act on reports |
| `LEGAL_AUTHORITY_REPORTING_PROCEDURE` | Child Safety `authorities` | Lawyer: how confirmed CSAM is reported (for example NCMEC or Indian authorities) |
| `LEGAL_SERVER_REGIONS` | Privacy `transfers` | Owner: hosting and provider regions |
| `LEGAL_ESCALATION_OWNER` | Not shown in any document | Owner: internal escalation owner |
| `LEGAL_RETENTION_MODERATION_DAYS` | Privacy `retention`, `deletion`; Terms `suspension-deletion` (default 180) | Lawyer approves the period |
| `LEGAL_REREGISTRATION_BLOCK_DAYS` | Privacy `deletion`; Terms `suspension-deletion` (default 180) | Lawyer approves the period |

The Play Console child-safety declaration also needs the child-safety contact and a public Child Safety Standards
URL on the production domain (`/child-safety-standards`). Staging is behind basic auth and must not be given to Play.

## 2. Lawyer review markers still in the documents

| Document | Marker |
|---|---|
| Terms `coins` | Pending lawyer approval: Coin expiry wording ("Coins do not expire while your account remains open", owner decision 2026-12-29; no expiry exists in code) |
| Terms `intellectual-property` | Pending lawyer review: notice process |
| Terms `disclaimers` | Pending lawyer review: liability cap or excluded loss wording |
| Terms `governing-law` | Pending lawyer review: governing law and jurisdiction |
| Terms `governing-law` | Pending lawyer review: complaint, mediation, arbitration or court process |
| Terms `contact` | Pending lawyer review: response timeline |
| Guidelines `appeals` | Pending lawyer review: appeal route and response timeline |
| Privacy `cookies` | Pending owner and lawyer review: analytics or advertising tools (owner must confirm production config; Firebase Cloud Messaging is push only) |
| Privacy `retention` | Pending lawyer review: retention periods for purchases, ledger, earnings, withdrawals and payout records |
| Privacy `retention` | Pending lawyer review: retention period of agreement acceptance records |
| Child Safety `authorities` | Pending lawyer review: reporting duties and evidence retention per country |

Lawyer approval is also needed for the text changed on 2026-12-29 (section 4).

## 3. Host Terms version 2026-12-29

`legal.host_terms.version` moved from 2026-12-28 to 2026-12-29 and `sha256` was recomputed from the rendered English
section, so every host must accept the new version before hosting again (HostTermsService checks the version). Changes:

- Gifts: the opening definition, a new paragraph in "3. Paid chats, calls and Coins" and the earnings formula in
  "4. Host earnings" now cover gifts. A host can ask for a gift; the member may accept or decline; requests expire.
  The host earns the plan's Host share of the rupee value of the gift's Coins, with the share and Coin value taken
  when the call was placed (`CallGiftService`, `CallService` snapshot).
- Neutral wording: "a plan she is eligible for" became "a plan that the Host is eligible for".
- The in-text version line reads 2026-12-29.

Lawyer approval is needed for this text too.

### Host Terms version 2026-12-30: withdrawal service fee

Withdrawal service fee (5%): Host Terms 2026-12-30 draft clause pending lawyer/CA review; GST treatment unconfirmed;
activation pending owner approval.

The version moved from 2026-12-29 to 2026-12-30 and `sha256` was recomputed. The clause is in "4. Host earnings,
withdrawals and deductions" and replaces the sentence that said there is no withdrawal fee. Every host must accept the
new version. The fee stays off (`WITHDRAWAL_SERVICE_FEE_ENABLED=false`); when approved, set
`WITHDRAWAL_SERVICE_FEE_TERMS_VERSION=2026-12-30`.

## 4. Changes made on 2026-12-29 (member terms version 2026-12-29)

`legal.member_terms.terms_of_service` and `community_guidelines` moved from 2026-12-28 to 2026-12-29, so members accept
the changed text again on next open. Host terms moved to 2026-12-29 as well (section 3).

- Billing: Android app purchases go through Google Play's billing system, and Google Play's refund policies apply.
  Website purchases, where offered, go through Razorpay. Google Play and an SMS delivery provider are named among
  the service providers.
- Coins: "Purchased Coins do not expire while your account remains open" (lawyer approval pending).
- Spotlight and gifts are described in Terms `coins` (from `SpotlightBookingService` and `config/call_gifts.php`).
- Offline-meeting advice was replaced with online safety guidance (Terms `offline-safety`, Guidelines `offline-meetings`, FAQ faq-39; ids unchanged). The ban on
  paid offline meetings stays.
- Deletion: erasure runs as an automatic process. Chat text that is evidence for an open serious report, a held or
  escalated report, or an admin suspension is hidden by that process and kept until the retention purge.
- Retention: fraud signals and payout fingerprints are erased at deletion, or kept for the moderation period after
  an admin suspension, an open serious report, or a held or escalated report (longer under a legal hold or an
  unresolved safety review). Agreement records lose IP and device details at deletion.
- FAQ: signed-out deletion by SMS code; Google Play refunds.

## 5. Data Safety form: draft mapping (owner verifies before submitting)

Checked against the code on 2026-12-29: `pubspec.yaml`, `AndroidManifest.xml`, backend models. The app has no
analytics, ads or crash-reporting SDK. It has no location permission. The owner must still confirm the
production configuration.

| Data type | Collected | Purpose | Notes |
|---|---|---|---|
| Name (display name), phone number, date of birth, gender, user-entered city | Yes, required | Account management, app functionality, fraud prevention | City is typed by the user, not device location |
| Photos and videos (profile photos, stories) | Yes, optional | App functionality | Stories expire |
| Messages (in-app chat) | Yes | App functionality, safety review | Erased at deletion, except evidence for open serious, held or escalated reports and admin suspensions |
| Audio and video (calls) | Processed ephemerally | App functionality | Carried by Agora; LUVZY does not record calls |
| Purchase history (Coins) | Yes | App functionality, fraud prevention | Card details stay with Google Play or Razorpay |
| Other financial info (host payout bank details) | Yes, hosts only | Payouts | Stored encrypted |
| Device or other IDs (FCM token, Firebase installation, keyed device hash) | Yes | Push notifications, fraud prevention | |
| App activity and diagnostics (security events, logs) | Yes | Security, fraud prevention | No third-party analytics |
| Location | No | | No location permission |

Service providers (Agora, Firebase Cloud Messaging, SMS delivery, Razorpay, Google Play, hosting) process data for
LUVZY; the owner and lawyer decide how each is declared under Play's "shared" definition. Encryption in transit:
yes (HTTPS). Deletion: in app, and on the web at `/delete-account` with SMS code.

## 6. Play policy risks for owner and specialist review (not changed)

- Paid conversations with hosts, where boys pay girls per minute, plus gifts and host earnings. Play may review
  this under its sexual content, dating and "compensated relationships" policies. Keep the listing,
  screenshots and description accurate. Keep the ban on paid offline meetings. The Terms already state that
  paying gives no relationship or meeting.
- Gender split: only boys pay and only girls host, and Spotlight is sold to boys and shown to girls. Business and
  legal must review this for discrimination and consumer-law risk.
- Spotlight: "featured on every girl's Home" marketing must match what the product does.
- Billing: Play Billing stays off (`GOOGLE_PLAY_BILLING_ENABLED=false`) until products, testers and an
  internal-track purchase are verified. Razorpay stays off in the Android app. Do not enable alternative billing.
- The production domain is not live yet (`luvzy.in` answers 444). Play needs public Privacy, Child Safety and
  account-deletion URLs.

## 7. Other copies of old wording

`lang/en/help.php` (no runtime consumer today) now matches `faq.json` for faq_06, faq_27, faq_38 and faq_39, and its
demo "payments" answer names Google Play for the app and Razorpay for the website.

## 8. Billing switches to keep off

- App `LUVZY_USER_CHOICE_BILLING`: release builds ignore it, and `tool/build_android_release.sh` stops with an error
  unless it is empty or `false` (owner decision 2026-12-29: Google Play Billing only, no alternative billing). Keep
  the server's `GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED` false as well.
- App `LUVZY_RAZORPAY_CHECKOUT` and `LUVZY_SIDELOAD_TEST_BILLING` are ignored or refused in release builds.
- Server: Android Razorpay orders need `RAZORPAY_ANDROID_ENABLED` and `RAZORPAY_IOS_ENABLED` both true and Play
  enrolment, or the sideload test mode (local or testing only). `GOOGLE_PLAY_BILLING_ENABLED` defaults to false.
