# OWNER APPROVAL REQUIRED — 2026-12-17 audit round

Nothing in this file has been changed in code. Each item needs an explicit owner decision. Silence is not approval. Policy sources and quotes are in `google-play-compliance.md`; code evidence is in `issues.md`.

Classification key: COMPLIANT, REQUIRES VERIFICATION, REQUIRES REDESIGN, POTENTIAL POLICY VIOLATION, CONFIRMED POLICY VIOLATION, OWNER DECISION REQUIRED.

## A. Google Play release blockers

### A1. In-app purchases of coins, gifts, Spotlight — REQUIRES REDESIGN (for the Play build)

- **Implementation:** coins are bought only via Razorpay on the website. The Android release build has no purchase path (owner decision D8; this round also hard-disabled Razorpay in release builds, MOB-04). Website and app share one coin wallet.
- **Policy:** Payments policy answer/10281818 and answer/9858738. Virtual currency, gifts with a platform commission, and profile boosts are digital goods that need Google Play Billing, or India user choice billing (answer/13306652) shown alongside Play Billing. "In-app virtual currencies must only be used within the app… for which they were purchased."
- **Risk:**
  - High for any in-app purchase via Razorpay or a link to the website (anti-steering).
  - The shared wallet is a further open question: a reviewer may treat coins bought on the website and spent in the app as a policy problem.
- **Options:**
  1. Integrate Play Billing consumable coin packs in the Android app. Smallest compliant path.
  2. Enroll in India user choice billing and offer Razorpay next to Play Billing, with the reduced fee, 24-hour reporting and PCI DSS.
  3. Ship the app with no in-app purchasing at all and no mention of buying elsewhere. Then confirm with Play Support whether the shared wallet is acceptable.
  4. Paid 1:1 calls might fall under the "1:1 online paid service" exemption. Coins as the payment instrument are not shown to qualify. Ask Play Support in writing.
- **Impact:** revenue split changes (Play fee); a new purchase integration in app and backend (server-side purchase token verification, acknowledgement or consumption, refunds).
- **Recommendation:** decide between options 1 and 2 before submission. Razorpay stays in TEST mode either way.

### A2. Compensated-dating policy risk of the host earnings model — POTENTIAL POLICY VIOLATION

- **Implementation:**
  - Boys pay coins per chat pack, per call minute and per gift.
  - Girls ("hosts") earn a host-plan percentage and withdraw INR.
  - Hosts are female only and payers male only.
  - There is a random call feature.
- **Policy:** Inappropriate Content answer/9878810 prohibits apps that "may be interpreted as providing or soliciting sexual acts in exchange for compensation, including… compensated dating or sexual arrangements where one participant is expected or implied to provide money, gifts, or financial support to another participant". The test is "appear to promote".
- **Risk:**
  - This is the highest-impact and most subjective risk. No official source clears the model.
  - Rejection or removal is possible, depending on wording, listing, profile content and moderation.
- **Options (no hiding or misrepresentation):**
  - Reword the store listing and in-app copy to conversation and companionship. No "date", "girlfriend" or earning promises in the listing.
  - Strict photo and solicitation moderation, including calls.
  - Verified real hosts with transparent pricing and payout terms.
  - Keep random call secondary.
  - Seek Google's written position before launch.
  - Withdrawals and host earnings remain an explicit business decision.
- **Impact:** possible changes to copy, onboarding and moderation operations; a fundamental model change only if Google says so.

### A3. Signed-out web account deletion — POTENTIAL POLICY VIOLATION (AUD-010)

- **Policy:** answer/13327111 requires a web link where users can request deletion without reinstalling the app.
- **Implementation:** the signed-out deletion page says no request is sent or stored.
- **Options:** a working web request form with phone OTP verification (reusing the existing OTP flow), processed by the existing deletion service; or an email/support workflow with identity checks.
- **Decision needed:** identity verification policy, and the retention disclosure.

### A4. Child Safety Standards — REQUIRES VERIFICATION, owner operations

- **Required:**
  - a public web page prohibiting CSAE that names the app or developer;
  - an in-app report flow (exists for profiles, chat, stories, and now calls);
  - a CSAM escalation process (report to the authority; India counsel to confirm);
  - a named child safety point of contact in Play Console;
  - self-certification.
- **Blocker:** the legal pages are still marked draft (AUD-009).

### A5. Play Console declarations — owner access required

Each item below needs Play Console access:
- Dating declaration and Restrict Minor Access.
- Target audience 18+.
- IARC content rating.
- Data safety form: phone, photos, messages, audio/video via Agora, device ids, FCM, payment metadata.
- Foreground service types (microphone, camera) with demo video.
- `USE_FULL_SCREEN_INTENT` declaration.
- Advertising ID declaration.
- Trader status.
- Closed testing: 12 testers for 14 days if a personal account created after 2023-11-13.
- App access credentials for reviewers.
- Release keystore and final package ID (AUD-014).
- `google-services.json` for the final package.

## B. Business rules with abuse paths (code unchanged; recommended fixes ready)

| ID | Rule today | Abuse | Recommended option | Impact |
|---|---|---|---|---|
| FIN-01 / SEC-M-02 | Chat pack messages 1..N-1 are free and never balance-checked (owner rule 2026-12-10). | A boy with 0 coins sends N-1 (19 with seeded plans) free messages to every girl; hosts earn nothing for them. | Require `balance >= pack price` to OPEN a pack (no debit until completion). | Boys with no coins can no longer start chats until they buy. |
| SEC-M-01 | Host auto-offline after 3 missed calls counts every caller and every decline. | One boy (or a few accounts) can force a host offline in seconds and repeat whenever she returns; a host declining a harasser 3 times takes herself offline. | Count at most one miss per caller per streak and count ring-outs only (not declines); optional per-pair call cooldown. | Unresponsive hosts still go offline; targeted abuse no longer works. |
| SEC-M-06 | No per-call gift count limit; bounded by daily coin caps (2000/sender, 1000/pair), the 100-coin reserve and 20 requests/min. 2026-12-11 notes said "max 50 per call". | None known; confirm the intended rule. | Confirm the current catalog/cap rules, or reinstate a per-call limit. | — |
| SEC-M-03 | A push registration (FCM fid) re-registered by another account moves to it. | If a fid leaked, an attacker could redirect a victim's pushes. No API exposes fids. | Keep as accepted risk (a stricter fix would silently drop call pushes for members who log out offline). | — |
| MOB-07 | Registration takes an 18+ checkbox; date of birth is checked only on profile edit and discovery. | A minor can tick the box. | Collect DOB at registration with a server-side 18+ check, or gate chat/calls on a completed profile with DOB. | One more sign-up field. |
| AUD-028 | Flutter shows an Earnings tab to boys (403 state); the website redirects them. | — | Hide for boys, or keep. | Presentation only. |

## C. Owner-only operations still blocking a production verdict

- **Production VPS audit:** SSH or read-only access is needed. Without it, infrastructure items are NOT VERIFIED: TLS, Nginx headers, workers `push,default,push-bulk`, Reverb supervision, scheduler, Redis exposure, backups and restore test, firewall, log rotation, `APP_DEBUG`, `TRUSTED_PROXIES`, `SESSION_SECURE_COOKIE`, Razorpay test key on the server.
- **Agora staging project** for live call and billing cut-off verification (AUD-005). Keep `AGORA_PAID_ENFORCEMENT_VERIFIED=false`.
- **Physical devices** free for testing: calls after the Agora extension excludes, Android 16 predictive back, call Report/Block, FCM.
- **Final legal text** (AUD-009).
- **Welcome video asset** (AUD-026).
