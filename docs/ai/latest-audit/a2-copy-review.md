# A2 copy and moderation review (draft for owner review)

Status: DRAFT. Nothing in this file has been applied to the app, website or backend. Owner approval is needed for every change (owner-decisions.md, A2: "Drafts go to the owner for review before any change ships").

Scope: copy toward conversation and companionship, no business model change. Boys still buy coins for chat packs, calls and gifts. Hosts still earn a share and withdraw. Copy must not hide the paid model. Policy basis: Inappropriate Content answer/9878810 (compensated dating, "appear to promote"), Payments answer/10281818 and answer/9858738 (transparency). Sources are in google-play-compliance.md.

Word on "companionship": the owner's wording uses it, but "companion" can read as paid companionship, which is close to the policy text ("sugar dating"). This draft uses "conversation" and "new friendships" instead. Owner to confirm (see section 4).

---

## 1. Proposed Play listing

### 1.1 Title (max 30 characters)

Suggested: **LUVZY: Talk and Connect** (23 characters). Keeps the brand. Avoids "date", "dating" and "girls".

### 1.2 Short description (max 80 characters)

Suggested (71 characters):

> Video and chat with active adult members. Prices in coins, shown first.

### 1.3 Full description (max 4000 characters)

Draft. Bracketed items need an owner decision before submission.

> LUVZY is a video and chat app for adults aged 18 and over. Talk with members who are online, make new friends, and take conversations at your own pace.
>
> WHAT YOU CAN DO
> - Browse member profiles and send an interest.
> - Chat with members. Chat packs are paid in coins.
> - Start an audio or video call. Calls are charged per minute in coins.
> - Send virtual gifts in coins.
> - Random calls connect you with a member you have not spoken to before. You can end a call or block a member at any time.
>
> PAID FEATURES, SHOWN BEFORE YOU PAY
> - Coins are bought in the app [through Google Play; confirm after decision A1].
> - Each chat pack, call minute and gift shows its coin price before you confirm.
> - Members who host take part in paid chats and calls. Hosts receive a share of the coins members spend with them, and can withdraw that share in rupees to a verified bank account.
> - Earnings are not guaranteed. They depend on your plan and activity. Your plan and share are shown in the app.
> - Unspent coins are not refunded [confirm refund terms].
>
> SAFETY
> - 18+ only. [Profile photos are reviewed before other members can see them. Confirm this is always on, see section 3.]
> - Phone numbers, email addresses, links and social media handles are not allowed in chat.
> - No nudity, sexual content, or requests for money or gifts outside the app.
> - Report or block any member from their profile, chat or call.
>
> Read our Terms, Privacy Policy and Community Guidelines at [LINK]. Account deletion: [LINK].

Why this wording: it says plainly that members pay coins and that hosts earn a share. It does not promise romance, dates, income or specific outcomes. A reviewer reading it cannot find a hidden paid model.

### 1.4 Category

Recommendation: **declare Dating**, not Social.

Reasons:
- Play says apps whose core function is matchmaking or dating must declare it. LUVZY has interest/like matching, discovery and random calls (lang/en/legal.php:199, "interests or matching").
- LUVZY's own Terms call it "a dating and social-connection service" (terms-of-service.json:14). Declaring Social while the Terms say dating is a misrepresentation risk (answer/10065487).
- Child Safety Standards apply to both Social and Dating (answer/14747720), so Social does not avoid those duties.
- Cost of Dating: Restrict Minor Access in Play Console, the dating declaration, and closer review. These are needed anyway if the matching features stay.
- Risk: a Dating declaration brings more scrutiny of the compensated-dating rule. The listing copy above is written to pass that scrutiny. Copy and declaration must agree.

Owner decision needed. Confirm with Play Support in writing before submission.

### 1.5 Screenshot captions (suggested)

1. Video calls with active members
2. Chat packs priced in coins
3. Prices shown before you spend
4. Report and block in two taps
5. Host earnings: your share, shown clearly

Screenshot rules:
- Real adult members only, with consent. No suggestive poses, lingerie, bedroom settings or cropped bodies.
- No hearts, kisses or romantic symbols in captions or images.
- Show the coin price on any paid-feature screenshot.
- Do not show the wallet balance of a real account.

---

## 2. Risky existing strings

File:line refs are the first line of each string. "Keep" rows are listed because they are good transparency copy and should not be changed by mistake.

### 2.1 Change

| File:line | Current text | Proposed text | Reason |
|---|---|---|---|
| luvzy-app/lib/core/text/app_text.dart:1760 | YOUR VIDEO DATING COMMUNITY | YOUR VIDEO CHAT COMMUNITY | "dating" on the home screen. |
| luvzy-backend/lang/en/home.php:79 | YOUR VIDEO DATING COMMUNITY | YOUR VIDEO CHAT COMMUNITY | Same string on the website. |
| luvzy-website/src/text/generated/en.json:1106 | YOUR VIDEO DATING COMMUNITY | YOUR VIDEO CHAT COMMUNITY | Generated from home.php; change the source, then regenerate. |
| luvzy-website/src/app/App.tsx:2462 | YOUR VIDEO DATING COMMUNITY (hard-coded) | Use the i18n key, then the new text | Bypasses i18n, so a text-only change will not fix it. |
| luvzy-backend/lang/en/home.php:77 | Boys Online | Members Online | Gendered payer/receiver labels read like a paid-companion marketplace. |
| luvzy-backend/lang/en/home.php:80 | Girls Online | Members Online | Same reason. |
| luvzy-backend/lang/en/home.php:40 | Online girls profiles | Members online | Same reason. |
| luvzy-backend/lang/en/home.php:46 | Active Boys | Active members | Same reason. |
| luvzy-backend/lang/en/home.php:43 | Meet boys who are active and send your interest. | Active members are online. Send an interest when you are ready. | Gender-to-payment framing. |
| luvzy-backend/lang/en/home.php:87 | Start Random Call | Start a random call | Lower-key label; random calls need the minor-block and opt-in review (see section 3). |
| luvzy-backend/lang/en/home.php:88 | Meet new people, start a video call, chat, and make real connections. | Talk with members who are online, start a video or audio call, or chat. | "Real connections" is romance-adjacent. |
| luvzy-backend/lang/en/help.php:297 | Is LUVZY a real dating service? | What kind of service is LUVZY? | Answer must stay honest; see next row. |
| luvzy-backend/lang/en/help.php:296 (answer) | Yes. Profiles, chats, calls and stories connect you with real members. | LUVZY is an 18+ app for video calls, chats and stories with members. Members buy coins for paid features, and hosts earn a share of coins members spend with them. | Must state the paid model in the answer. |
| luvzy-backend/lang/en/help.php:199 | A better dating experience starts with clarity and care. | Clear rules keep conversations respectful and safe. | "Dating" in terms intro. Keep the `:br` tags. |
| luvzy-backend/lang/en/help.php:453 | Does using LUVZY guarantee that I can earn money? | Can I earn money on LUVZY? | "Guarantee" plus "earn money" in a question is a promise-style phrase. The answer (line 454) already says "No" and can stay. |
| luvzy-backend/lang/en/legal.php:11 and resources/documents/community-guidelines.json:10 | ...appear as participants in user profiles or live dating interactions | ...appear as participants in user profiles or live interactions | "dating" in the 18+ rule. |
| luvzy-backend/lang/en/legal.php:56 and resources/documents/community-guidelines.json:70 | LUVZY is for respectful dating and communication, not pornography... | LUVZY is for respectful conversation and new friendships, not pornography... | Core copy. Avoids "dating" and "companionship" (see section 4). |
| luvzy-backend/lang/en/legal.php:181 and resources/documents/terms-of-service.json:14 | ...a dating and social-connection service... | Follow the category decision in section 1.4. If Dating is declared, keep this wording and say it is a paid service. | Legal text must match the Play category. |
| luvzy-backend/lang/en/legal.php:418 and resources/documents/privacy-policy.json:15 | ...a dating and social-connection platform... | Same rule as above. | Privacy policy must match the category. |
| luvzy-backend/lang/en/legal.php:454 and resources/documents/privacy-policy.json:75 | Your profile and dating preferences... | Your profile and preferences... | Field wording. Check the actual field name first. |
| luvzy-backend/lang/en/legal.php:106 and resources/documents/community-guidelines.json:136 | Do not promise romance, an offline meeting or exclusive attention in exchange for unauthorized payments. | Do not offer or imply romance, sexual services, an offline meeting or exclusive attention in exchange for coins, gifts or money. | Closes the "appear to promote" gap. |
| luvzy-backend/lang/en/legal.php:189 and resources/documents/terms-of-service.json:25 | Before publishing: Google Play has specific age-restriction requirements... | Delete. | A drafting note is in shipped legal text. Also check legal.php:214, 256, 556 and terms-of-service.json:62, 131. |
| luvzy-backend/lang/en/auth.php:72 | Meet people who match your vibe. | Meet people who share your interests. | "Match" is dating-app language. Low risk. |
| luvzy-backend/lang/en/calls.php:21 | +₹:amount (label "earned") | Your share +₹:amount | "Earned" on a live tile reads like income pressure. |
| luvzy-app/lib/core/text/app_text.dart:524 (callsLiveCoinLineEarned) and calls.php:192 | Earned ₹$amount so far | Your share so far: ₹$amount | Same reason. Factual. |
| luvzy-app/lib/core/text/app_text.dart:736 and 744 | You received $coins coins. Earned ₹$amount so far / $name sent you a $gift. Earned ₹$amount so far | You received $coins coins. Your share so far: ₹$amount / $name sent you a $gift. Your share so far: ₹$amount | Gift copy must show the host share as a share. |
| luvzy-app/lib/core/text/app_text.dart:2880-2881 | You earn $amount / You earn $amount / min | Your share: $amount / Your share: $amount / min | Factual; avoids a promise of income. |
| luvzy-app/lib/core/text/app_text.dart:2884 and 2886 | Choose what members pay to chat and call with you. You earn $percent of every chat pack and call minute. | Choose your plan. Members pay coins for chats and calls with you at your plan's rates. Your share of each chat pack and call minute is $percent. | Keeps the disclosure; drops "You earn" framing. |
| luvzy-app/lib/core/text/app_text.dart:3019 | Choose your plan and see what you earn from chats and calls. | Choose your plan and see your share from chats and calls. | Same. |
| luvzy-app/lib/core/text/app_text.dart:3040 | You earned | Your share | Same. |
| luvzy-app/lib/modules/wallet/wallet/presentation/widgets/wallet_placeholders.dart:47 and luvzy-backend/database/seeders/CoinPackageSeeder.php:27 | "Hot" badge; "Red Hot Package" | "Most popular"; "Popular Package" | "Hot" is a sexual-adjacent word on a paid item. The seeder row is in the database; change it in the admin catalog, not by code alone. |
| luvzy-website/src/app/App.tsx:4778 | lower.includes('hot') icon rule | Keyed on the new badge text | Icon key is tied to the word "hot". Code change, not copy. |

### 2.2 Keep (good transparency copy)

Do not change these. They already show the paid model honestly.

- app_text.dart:1524-1525 and earnings.php:30: "Calling coins are purchased and cannot be withdrawn. Earnings are credited in rupees..."
- app_text.dart:2864 and host_plans.php:33: "Members pay in coins at your plan's rates. Your share is added to Earnings as ₹ after every chat pack and call minute..."
- app_text.dart:2861 and host_plans.php:24: "Your account is not set up to earn from chats and calls yet."
- app_text.dart:2718 and 2734: Razorpay test-mode notices. Keep while Razorpay stays in test mode.
- legal.php:102 (coins_and_earnings title): "Coins, gifts and earnings must never be used to pressure people."
- legal.php:255: "Any advertised earnings are not guaranteed."
- legal.php:316: "Claim romantic feelings... in order to keep a member paying" is banned. Keep.
- calls.php:391: "Paid call · earnings are credited per minute."
- help.php:454: "No. Earnings, if offered, are available only under a defined eligible programme..."

---

## 3. Moderation proposal

Status key: EXISTS (cite file) or NEW.

### 3.1 Profile photos

| Rule | Status | Evidence |
|---|---|---|
| JPG, PNG or WebP only; max 5 MB; max 4096 x 4096 px | EXISTS | UploadProfileImageRequest.php:19 |
| Metadata (EXIF/GPS) stripped by re-encoding | EXISTS | ProfileImageSubmissionService.php:23 |
| Admin review queue with approve/reject and reason | EXISTS | ProfileImageReviewService, ProfileImageReviewController, ReviewProfileImageRequest.php:21 |
| Photo held as pending until reviewed | PARTIAL: only when StorySetting `media_review_required` is on | ProfileImageSubmissionService.php:47-52. Otherwise photos go live as "approved" at upload. |
| Always review every new or changed profile photo (ignore the setting for profiles) | NEW | Make review unconditional for `profile_image`. |
| Nudity, sexual content and suggestive-pose check, with reviewer checklist | NEW | Written checklist; optional automated image classifier (owner decision on vendor and cost). |
| One clear face, real adult, no group shots, no logos or text with contact details | NEW | Reviewer checklist; reject reason codes. |
| Re-review when a photo is replaced | PARTIAL | Replacement sets pending only when the setting is on (same code path). |
| Suspend profile photo visibility on repeated rejects | NEW | Strike counter; threshold to be set by owner. |

### 3.2 Name, bio and text solicitation

| Rule | Status | Evidence |
|---|---|---|
| Chat messages: block phone numbers, email, links, @handles, named social platforms, spelled-out phone numbers | EXISTS | ChatContactDetailsGuard.php:11-92; used at ChatMessagingService.php:253 |
| Same filter on call rating comments | EXISTS | CallRatingService.php:61 |
| Same filter on bios, names, city, story captions, gift messages, Spotlight text | NEW | The guard has no other call sites (checked). Bio max is 5000 characters in admin UpdateUserRequest.php:58. |
| Name rule: letters, spaces, dots, apostrophes and hyphens only | EXISTS | Api/App/Auth/RegisterCustomerRequest.php:27 (and Website/Auth/RegisterCustomerRequest.php:38) |
| UPI or payment handles (for example name@bank) | NEW | Guard's email rule needs a dot in the domain, so "name@okaxis" is not caught (ChatContactDetailsGuard.php:42). |
| "Send money", "pay me", "gift me", "paytm/gpay/phonepe" and similar | NEW | Plain term list, with a review queue (not an auto-block), to limit false positives. |
| Sexual-solicitation terms list | NEW | No keyword list found in app/ for sexual terms. Owner to approve the list. |
| Offline meeting or "pay for time" offers | NEW | Keyword list plus report flow. |

### 3.3 Reports

| Item | Status | Evidence |
|---|---|---|
| User report with category, details (max 1000), block option | EXISTS | StoreUserReportRequest.php:15-28 |
| Categories: spam, harassment, impersonation, inappropriate_content, other | EXISTS | StoreUserReportRequest.php:15 |
| Attach chat messages to a report (max 20) | EXISTS | StoreUserReportRequest.php:35-37 |
| Story reports | EXISTS | StoryReportRequest.php; admin routes web.php:141-144 |
| Call-specific report reason | UNVERIFIED: no call-report route found in routes/ during this scan. Confirm before adding. | Admin call index only: CallSessionController.php |
| New categories: sexual_content, solicitation_or_payment, off_platform_payment, underage_suspected, pressure_for_coins | NEW | Add to CATEGORIES; update admin filters. |
| Report from a call (one tap, with call id) | NEW | Needs API and admin work. |

### 3.4 Enforcement

| Action | Status | Evidence |
|---|---|---|
| Admin suspend and lock accounts | EXISTS | Admin/UserController.php (suspend and lock actions) |
| Report status workflow (reports.review permission) | EXISTS | routes/web.php:155-158 |
| Withdrawal review can stop a payout | EXISTS | Services/Admin/WithdrawalReviewService.php |
| Auto-hold host withdrawals when a host has open solicitation reports | NEW | Hold rule in HostWithdrawalService. Owner decides threshold. |
| Auto-hide a bio or photo after N confirmed reports | NEW | Threshold to set. |
| Strike policy (warning, then suspend, then ban) | NEW | Written policy in Community Guidelines. |
| Ban on re-registration from the same phone or device | UNVERIFIED | Terms mention device and phone checks (terms-of-service.json:32). Not traced in code. Check before promising it. |
| Public CSAE policy and in-app reporting for calls | Required by Child Safety (answer/14747720) | Tracked in owner-decisions.md A4. |

---

## 4. Open questions for the owner

1. **Category.** Dating (recommended) or Social? This changes legal text in section 2.1.
2. **"Companionship".** Confirm you accept "conversation and new friendships" instead. "Companion" can read as paid companionship.
3. **Profile photo review.** Confirm that every profile photo is reviewed before it goes live. Today this depends on the story setting `media_review_required`. Is a reviewer team in place for this volume?
4. **Random calls.** Keep as a visible feature, or move it behind an opt-in? Play answer/16302250 treats random connection as a minor-block trigger.
5. **Coin purchase path.** The listing text says "bought in the app" but this depends on decision A1 (Play Billing vs Razorpay). Which is it?
6. **Shared wallet.** Coins bought on the website and spent in the app are an open Play question (answer/10281818). Until answered, the listing should not promise either.
7. **Refunds.** Current app text says unspent coins are not refunded. Confirm this matches the Terms and any consumer-law duty in India.
8. **Hosts and earnings.** Is "hosts" the right public word? Confirm the share numbers shown in listing copy match the live plans (HostCallPlanSeeder).
9. **Legal review.** Who signs off on the Terms and Privacy text changes? Drafting notes ("Before publishing") must be removed first.
10. **Written view.** Will you ask Play Support in writing whether this copy and model are acceptable? Recommended before submission.
11. **Moderation spend.** Automated nudity classifier, reviewer headcount, and the strike thresholds in section 3.

---

## Evidence checked

- luvzy-app/lib/core/text/app_text.dart (lines cited above)
- luvzy-backend/lang/en/{home,help,legal,calls,auth}.php, resources/documents/*.json, database/seeders/CoinPackageSeeder.php
- luvzy-website/src/app/App.tsx:2462, :4778; src/text/generated/en.json:1106
- luvzy-backend/app/Support/ChatContactDetailsGuard.php, app/Services/ProfileImageSubmissionService.php, app/Http/Requests/Api/Safety/StoreUserReportRequest.php, app/Http/Requests/Api/Website/Home/UploadProfileImageRequest.php
- luvzy-backend/docs/ai/latest-audit/google-play-compliance.md, owner-decisions.md
- No store listing draft exists in the repos. The Play listing above is new.
- Not checked: full Dart and TSX text outside app_text.dart; notification and SMS templates beyond NotificationTemplateSeeder (no risky term found in a targeted scan); whether the Android build loads app_text.dart strings only.
