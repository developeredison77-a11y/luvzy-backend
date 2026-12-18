# Google Play compliance — 2026-12-17 audit round

Status: research complete; code evidence and owner decisions are added in later sections. Policy text was fetched from official Google pages on 2026-12-17. WebFetch returns condensed text, so quotes are as extracted, not guaranteed word for word. A row marked "not fetched" is not authoritative.

Status key: C = COMPLIANT, V = REQUIRES VERIFICATION, R = REQUIRES REDESIGN, P = POTENTIAL POLICY VIOLATION, O = OWNER DECISION REQUIRED.

## 1. Dating apps, minors, age verification

| Requirement | Source | Fetched | Key quote | Meaning for LUVZY | Status |
|---|---|---|---|---|---|
| Block minors | support.google.com/googleplay/android-developer/answer/16302250 | yes | Apps "whose core functionality is to facilitate matchmaking or dating" must "use the Play Console functionality and tools to block minors." | Dating is core, so Restrict Minor Access is required in Play Console. | V |
| "Dating" declaration | answer/16302250 (search snippet); answer/16926792 (fetched, 15 Apr 2026 announcement) | partial | "A Dating app is an app that declares itself as a 'Dating' app in Play Console." | Declaring Dating also brings Child Safety Standards into scope. | V |
| Random chat | answer/16302250 | yes | Apps "randomly connecting users to spontaneously communicate with people they do not know" must block minors. | The random call feature is covered either way, because the app is already a dating app. | V |
| New random/anonymous chat rules | answer/17134731 (15 Jul 2026) | headline only | "new requirements and restrictions for anonymous chat and random chat apps" | Full text not retrieved. Owner or lead must read the full announcement before submission. | V |
| Target audience | answer/16838200 | not fetched | Search snippet only: misrepresenting target audience may lead to removal. | Declare adults only, with no child appeal. | V |
| Content rating | answer/9859455 | yes (thin) | "we don't allow unrated apps on Google Play." | Answer the IARC questionnaire truthfully: UGC, user interaction, sexual themes. | V |
| Age verification | answer/18100766 (29 Oct 2026) | yes | "Play Age Signals: Launching globally." | No specific method is mandated. The app's own 18+ gate plus Restrict Minor Access. | O |

## 2. Child Safety Standards

| Requirement | Source | Fetched | Key quote | Meaning | Status |
|---|---|---|---|---|---|
| Scope | answer/14747720 | yes | "Anonymous and Random chat apps, and apps in the Social and Dating categories are currently in scope." | In scope. | V |
| Published standards | answer/14747720 | yes | "a web resource that is globally accessible"; must reference the app or developer name; link it in Console. | A public page prohibiting CSAE is needed (terms or community guidelines). Legal text is still draft (AUD-009). | V |
| In-app reporting | answer/14747720 | yes | "You must certify that you have an in-app mechanism." | A report flow for profiles, chat, stories and calls; see the code evidence section. | V |
| CSAM handling | answer/9878809; answer/14747720 | yes | Report confirmed CSAM to NCMEC "or a regional authority"; "Don't ignore reports." | A documented takedown and escalation process is needed (owner/legal). | V |
| Point of contact | answer/14747720 | yes | "You must designate your point of contact in Play Console." | Owner names a person. | O |
| Declaration | answer/14594990 | yes | "self-certify compliance on Play Console before publishing." | Pre-publish self-certification (owner). | V |

## 3. User-generated content

| Requirement | Source | Fetched | Key quote | Meaning | Status |
|---|---|---|---|---|---|
| Terms acceptance | answer/9876937 | yes | Users accept terms "before users can create or upload UGC." | Sign-up acceptance must exist (agreement acceptance exists in the backend; verify the app flow). | V |
| Report and block | answer/9876937 | yes | "in-app system for reporting and blocking objectionable UGC and users"; 1:1 features need in-app blocking. | Chat, calls, stories, comments. | V |
| Moderation | answer/9876937 | yes | "robust, effective, and ongoing UGC moderation" | Story approval exists; profile photo and bio moderation must be verified. | V |
| Monetization safeguards | answer/9876937 | yes | "safeguards so in-app monetization doesn't encourage objectionable behavior" | Directly relevant to coins, gifts, Spotlight. | V |
| Sexual UGC | answer/9876937 | yes | Includes "paid features that mainly encourage sharing objectionable content." | Profile photos and calls need moderation. | V |

## 4. Business-model risk

| Requirement | Source | Fetched | Key quote | Meaning | Status |
|---|---|---|---|---|---|
| Compensated dating | answer/9878810 | yes | "Apps that promote sex-related entertainment, escort services, or other services that may be interpreted as providing or soliciting sexual acts in exchange for compensation, including, but not limited to compensated dating or sexual arrangements where one participant is expected or implied to provide money, gifts, or financial support to another participant ('sugar dating')." | A reviewer could read "boys pay per minute to talk to girls who withdraw cash" as this pattern. | O |
| General rule | answer/9878810 | yes | "We don't allow apps or app content that appear to promote or solicit a sexual act in exchange for compensation." | The test is "appear to"; wording, listing and in-app content matter. | O |
| Host payouts | none found | — | No Play policy found on user-to-user cash-out. | No source either permits or prohibits it. | O |
| Misrepresentation | answer/9888077; answer/10065487 | yes | "false or misleading information or claims" | Operator-run or fake host personas would be misleading. | V |

Assessment, from the sources only. The prohibition targets sexual acts for compensation, and paid non-sexual conversation is not named. But "sugar dating", "implied" and "appear to promote" give a reviewer room to treat per-minute pay for 1:1 time with withdrawable earnings as a transactional arrangement.

- Raises risk: female-only hosts with male-only payers; marketing about earning, dates or "girlfriend"; gift-for-attention mechanics; sexualized profiles; random pairing of strangers.
- Lowers risk: conversation and companionship wording with no romantic or sexual promise; strict nudity and solicitation moderation including calls; report and block; 18+ gate; transparent pricing and payout terms; verified real hosts; neutral store listing.

No source clears the model.

## 5. Payments

| Requirement | Source | Fetched | Key quote | Meaning | Status |
|---|---|---|---|---|---|
| Virtual currency | answer/10281818; answer/9858738 | yes | "Digital items (such as virtual currencies…)" must use Play billing. "In-app virtual currencies must only be used within the app… for which they were purchased." | Coin packs need Play Billing (consumables). Coins bought on the website cannot be used in the app under this rule, because LUVZY shares one wallet across website and app. | R |
| 1:1 service exemption | answer/10281818 | yes | "If your app provides a 1:1 online paid service, you are not required to use Google Play's billing system if: the paid service is between two individuals" and "not available for replay afterwards". Examples: classes, coaching, advisory. | A live 1:1 call could fit, but LUVZY sells coins and takes a commission. Paying with in-app coins is a digital item purchase, which the exemption is not shown to cover. Ask Play Support in writing. | O |
| Tips and gifts | answer/10281818 | yes | Peer-to-peer only if "100% of the tip… goes to the creator" and it "does not grant access to any digital content". Otherwise Play billing "must be used." | Gifts with a host-plan commission fail both conditions, so they need Play Billing. | R |
| Spotlight and boosts | answer/9858738 | yes | In-app functionality sold for money requires Play billing unless section 3, 8 or 9 applies. | Needs Play Billing. | R |
| Steering | answer/9858738 | yes | Section 4 prohibits leading users to other payment methods, except sections 8 and 9. | No Razorpay links or UPI buttons in the release app unless enrolled. | R |
| India user choice billing | answer/13306652; answer/13821247 | yes | Developers can offer "an alternative billing system alongside Google Play's"; fee "reduced by 4%"; report "within 24 hours"; PCI DSS; enroll in Console. | Razorpay in the app is possible only if enrolled and shown beside Play Billing. Without enrollment, no in-app Razorpay. | O |

Current implementation fact (earlier rounds): Razorpay is disabled in Android release builds (owner decision D8 allows it only in sideloaded debug APKs). The release app therefore sells nothing in-app today. Whether website-bought coins can be spent in the Play app is the open question in the first row.

## 6. Privacy, Data safety, account deletion

| Requirement | Source | Fetched | Key quote | Meaning | Status |
|---|---|---|---|---|---|
| Data safety form | answer/10787469 | yes | Developers are "solely responsible" for accuracy. | Declare camera, microphone, chat, photos, phone number, payment metadata, and SDK data (Agora, Firebase). | V |
| Prominent disclosure | answer/10144311 | yes | Shown "within the app itself", "immediately before" the permission prompt. | The permission page exists; verify it precedes camera and microphone prompts. | V |
| In-app deletion | answer/13327111 | yes | "an in-app path to delete their app accounts and associated data" | Exists. | C |
| Web deletion | answer/13327111 | yes | A web link to request deletion "without reinstalling the app." | Signed-out deletion page is non-functional (AUD-010). | P |
| Trader status | answer/18100766 | yes | "Starting November 2026, developers must declare trader status." | Region scope unconfirmed. | V |

## 7. Technical

| Requirement | Source | Fetched | Key quote | Meaning | Status |
|---|---|---|---|---|---|
| Target API | answer/11926878 | yes | New apps and updates "must target Android 16 (API level 36) or higher" from Aug 31, 2026 (extension to Nov 1, 2026). | Must target API 36 now. | V |
| 16 KB pages | developer.android.com/guide/practices/page-sizes | yes | "Starting February 1, 2027, if your app updates don't support 16 KB memory page sizes, you won't be able to release these updates." | Check Agora and Flutter native libraries. | V |
| Foreground service types | answer/13392821 | yes | Declare each type used, with a description and demo video. | Likely phoneCall/microphone/camera. | V |
| Full-screen intent | answer/13392821 | yes | Default only for "calling or alarm" core apps; Console declaration required. | Calling app; declaration needed. | V |
| Photo and video permissions | answer/14115180 | yes | `READ_MEDIA_IMAGES`/`READ_MEDIA_VIDEO` only for core broad access. | Use the system photo picker. | V |

## 8. Developer account

| Requirement | Source | Fetched | Key quote | Meaning | Status |
|---|---|---|---|---|---|
| Closed testing | answer/14151465 | yes | "At least 12 testers… opted in", 14 consecutive days. | Personal accounts created after Nov 13, 2023 only. | O |
| Developer verification | developer.android.com/developer-verification/guides | yes | Starts Sep 30, 2026 in Brazil, Indonesia, Singapore, Thailand; global in 2027. | India not in the first wave. | V |

## Top rejection risks (ranked)

1. Coins and paid features sold outside Play Billing, including website-bought coins spent in the app.
2. Compensated dating / appearance of paid arrangements. This is the highest impact and most subjective risk.
3. Missing web account deletion.
4. Child Safety Standards: published standards, contact and declaration.
5. Minor-access and content-rating declarations.
6. Technical: target API 36, 16 KB alignment, foreground service and full-screen intent declarations, photo permissions.
7. Random call feature under the July 2026 random-chat requirements.

## Pages that failed or were thin

answer/9876714 (deadlines, truncated); answer/14747720 (no deadline); answer/9859455 (thin); play.google/developer-content-policy (titles only); answer/16838200, 17036597, 14585136 (not fetched); answer/17134731 (headline only); answer/10065487 (no fake-profile text). No Play source found on user-to-user payouts. The 1:1 exemption extraction may have dropped conditions.
