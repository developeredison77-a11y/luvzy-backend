# Play Store listing recommendation (2026-12-22)

**Draft for owner review. Not submitted. Not validated by Google.**

Docs only. No code was changed. Nothing here is published. Sources are in the existing audit files named in each section. Policy quotes come only from `google-play-compliance.md` (and the URLs cited there). Payments are BLOCKED - OWNER RESERVED PAYMENT VERIFICATION, so the listing says nothing about how coins are bought.

Limits: short description 80 characters (confirmed, checklist section 12). Title 30 and full description 4,000 are the usual Console limits, not confirmed by a fetched page. Verify in the Console.

---

## 1. Category: Dating (recommended)

**Recommendation: declare Dating.** This matches owner decision "Store category: Dating" (`owner-decisions.md`).

Why, tied to what the product does:
- LUVZY has profiles, discovery, likes/interests and matching, plus a random call. Play says apps whose core function is matchmaking or dating must "use the Play Console functionality and tools to block minors" (answer/16302250, `google-play-compliance.md` section 1). Matching is a core path, so declaring Social would risk a misrepresentation finding (answer/10065487).
- The random call is covered by the same minor-block rule either way (answer/16302250).
- Social would not avoid duties. Child Safety Standards apply to "Anonymous and Random chat apps, and apps in the Social and Dating categories" (answer/14747720, section 2).

What Dating costs:
- Use Restrict Minor Access in Play Console (required).
- Dating declaration in Console, plus closer review.
- Child Safety Standards: public page, in-app reporting, named contact (owner).
- Read the full random-chat announcement answer/17134731 before submission (only the headline was fetched).
- More scrutiny of the compensated-dating rule (answer/9878810). See section 4.2.

**Consistency with the Terms (finding).** The earlier audit files say the Terms call LUVZY "a dating and social-connection service". That is stale. The current `terms-of-service.json` (section "Agreement and service operator") says "a social-connection service for conversation and companionship between adult members". It lists "suggestions or introductions" and "interests" under "What LUVZY provides". The word "dating" no longer appears in the Terms, Privacy Policy, Community Guidelines or FAQ (searched 2026-12-22). So:
- Dating declaration + listing that avoids "dating" + Terms that avoid "dating" is consistent in wording, but the declaration says more than the text.
- The listing, the Dating declaration and the Terms must describe the same product. Whatever the owner picks for the category and for "companionship" (section 4.2), apply it in all three.
- Owner decides whether to add a plain sentence to the Terms that matching and introductions between adults are a feature (it is already listed as "suggestions or introductions").

If the owner prefers Social: say so to Play Support in writing first, and expect a mismatch risk because matching exists.

---

## 2. Title (max 30 characters)

| Option | Chars | Note |
|---|---|---|
| `LUVZY: Chat and Video Calls` | 27 | Recommended. Says what the app does. No "dating", "girls", "earn", "money", "cash" or "free coins". |
| `LUVZY: Talk and Connect` | 23 | Safe, vaguer. From `a2-copy-review.md` 1.1. |
| `LUVZY` | 5 | Brand only. Weakest for search. |

Do not add keywords or emoji to the title. Do not use "100%", "#1", "free" or "best".

---

## 3. Short description (max 80 characters)

| Option | Chars |
|---|---|
| A (recommended): `Adults 18+ only. Chat, voice and video calls with members. Paid in coins.` | 73 |
| B: `Meet adults 18+, chat and talk live. Chats and calls are paid with coins.` | 73 |
| C: `A private space to connect. Chat and call adults 18+. Coins pay for features.` | 77 |

Option A is recommended. It states 18+, the core features and the paid model in one line. Option B uses "meet", which leans toward Dating wording. Option C reuses the home hero text.

Character counts are checked in section 9.

---

## 4. Full description (max 4,000 characters)

### 4.1 Paste-ready text

Recommended version. It does not use "companion" or "companionship".

```
LUVZY is an app for adults aged 18 and over. Create a profile, discover members, chat, and talk live over audio or video calls.

WHAT YOU CAN DO
- Create a profile with your photos, interests and city.
- Browse members and send an interest. When two members like each other, they match.
- Chat with members in private conversations.
- Make one-to-one audio and video calls.
- Send virtual gifts during calls.
- Share short stories.
- Try a random call to talk with someone new.
- Report or block any member at any time.

COINS AND PAID FEATURES
LUVZY uses coins. Some features cost coins.
- Chats are sold in packs of 20 messages. The pack price is shown before you pay.
- Audio and video calls are charged per minute. The rate is shown before a call starts.
- Gifts cost coins. The price is shown before you send.
- Members can buy a Spotlight to appear in a featured place.
- Coin purchases by members are final and non-refundable, except where the law requires otherwise.
Check prices on each screen before you confirm.

HOSTS
Some members join as hosts. Hosts are reviewed by our team before they can receive earnings. A host receives a share of the coins members spend on chats, calls and gifts with them. Hosts can request a withdrawal when their balance reaches the minimum, and each request is reviewed by our team. A paid chat or call is paid time and conversation. It does not promise a relationship, a meeting or any particular response.

SAFETY TOOLS
- LUVZY is for adults aged 18 and over. We ask for your date of birth when you sign up.
- Sign-in uses a one-time code sent to your phone number.
- You can report or block a member from the app.
- Sexual content, harassment, scams, payment demands and any child sexual abuse or exploitation are not allowed. Read our Community Guidelines.
- A profile or verification mark does not guarantee who someone is. Use your own judgment and stop contact if you feel unsafe.

CALLS AND PERMISSIONS
Calls use your camera and microphone, only when you start or answer a call. Live audio and video are carried by a third-party service. LUVZY does not record calls.

YOUR ACCOUNT
You can delete your account in the app (My profile, Delete account) or on our website.

Please read our Terms of Service, Privacy Policy and Community Guidelines before you sign up.
```

### 4.2 "Companionship" wording: risk and choice

The owner brief asks that the description represent "companionship" functionality. The Terms use it ("conversation and companionship between adult members").

Risk:
- Play's compensated-dating rule covers "compensated dating or sexual arrangements where one participant is expected or implied to provide money, gifts, or financial support to another participant ('sugar dating')", and "apps or app content that appear to promote or solicit a sexual act in exchange for compensation" (answer/9878810, `google-play-compliance.md` section 4).
- The test is "appear to". LUVZY already has male-paying and female-earning roles, paid calls, gifts and withdrawals. "Companionship" in the listing adds a word a reviewer may read as paid companionship. `google-play-compliance.md` section 4 lists "companionship wording with no romantic or sexual promise" as lowering risk, but only together with strict moderation and a neutral listing. No Play source clears the model.

Options:
1. **Recommended: leave "companion" and "companionship" out of the listing.** Use "conversation" and "connect". The functionality is still fully described (chat, calls, gifts, hosts). Nothing is hidden: section 4.1 states the paid host model outright.
2. Use it once, with the existing disclaimer: "Talk, chat and enjoy conversation and companionship with adults 18 and over. A paid chat or call is paid time and conversation. It does not promise a relationship, a meeting or any particular response." The disclaimer sentence is from `terms-of-service.json` (What LUVZY provides). Higher review risk.
3. Never use "date", "dating", "girlfriend", "partner" or "romance" in the listing. This applies to both options.

The final choice is the owner's. Whichever is chosen must also match the Terms and the Dating declaration (section 1).

### 4.3 Wording rules applied

- No referral program, "invite", "bonus coins for friends" or "refer and earn".
- No "earn", "income", "cash", "money", "free coins" or any figure for host earnings.
- No "safe", "secure", "100% safe", "verified users", "private and secure" or "fully moderated". Only verified hosts are admin-reviewed; members (boys) are not. Safety tools are described as tools, not as outcomes.
- No coin or rupee prices (none are fixed in the docs used here).
- No statement about where coins are bought (payment path is an open owner decision; BLOCKED - OWNER RESERVED PAYMENT VERIFICATION).
- No promise of replies, matches, dates or relationships.

---

## 5. Screenshots and promo review

### 5.1 Technical limits (from `play-console-submission-checklist.md` section 13)

Feature graphic 1024 x 500 px, JPEG or 24-bit PNG, no alpha. Phone screenshots 2 to 8, each side 320 to 3,840 px; at least 4 at 1080 px minimum recommended for store features. Tablet and foldable only if targeting those devices.

### 5.2 Source of images

- **Use demo data only.** Create a demo build or demo accounts with synthetic or licensed adult people and fictional names and cities. Never capture real member photos, names, phone numbers or wallet balances.
- **FLAG_SECURE note.** The app sets screen-capture protection on sensitive screens, so ordinary device screenshots of calls may be blank or blocked. Produce store screenshots from a demo build where the flag is off for the capture only, or from design mockups built from the real UI. Do not ship that demo build. (I did not verify in code which screens set FLAG_SECURE in this pass. Owner or the app engineer to confirm.)
- Keep demo coin amounts and prices consistent with what the app really charges at submission time.

### 5.3 Show

1. Home or discovery with demo profiles (adult, clothed, neutral photos).
2. Chat list and a chat with the chat pack price visible.
3. Call screen (audio or video) with the per-minute rate visible before the call.
4. A gift selection with coin prices visible.
5. Report and block menu (shows the safety tools).
6. Sign-up screen with the 18+ date-of-birth step.
7. Optional: stories.

Show the coin price on every paid-feature screenshot.

### 5.4 Avoid

- The referral or "Invite friends" screen. Do not show it anywhere in the listing.
- The host Earnings or Withdrawal screens, plan percentages, or any rupee earnings figure. Do not show a balance in rupees.
- Any caption with "earn", "income", "cash", "free coins", "girlfriend", "date", hearts, kisses or romantic symbols.
- Suggestive imagery: lingerie, bedroom settings, cropped bodies, suggestive poses. No minors or people who look under 18.
- Real user photos without written consent. Visible real phone numbers or emails.
- Claims in captions such as "safe", "verified", "secure", "guaranteed replies".
- Spotlight screen only if the price is visible; it is optional.

### 5.5 Suggested captions (neutral)

1. Chat and call adult members
2. Chat packs, priced in coins
3. See the call rate before you start
4. Report or block in a few taps
5. Adults 18+ only

(The earlier `a2-copy-review.md` caption 5 "Host earnings: your share, shown clearly" is dropped here, because showing earnings in the store is an owner decision; see section 8, item 4.)

### 5.6 Feature graphic

Text guidance: the brand name, plus one plain line such as "Chat and video calls for adults 18+". No people close-up, no hearts, no money or coin-pile imagery, no price claims, no "free", no earnings text. Keep text inside the safe center area so it is not cropped.

### 5.7 Video

If a promo video is added, apply the same rules: demo data, no referral or earnings, prices visible, nothing suggestive. Foreground-service demo videos for the Console declarations are separate (checklist section 8).

---

## 6. Claims checklist

Status: OK = implemented or stated in the cited file. CONFIRM = owner or engineer must confirm before submission. Evidence is taken from the existing audit docs, the legal JSON and the app text. I did not re-run the app.

| Claim in description | Where implemented or stated | Status |
|---|---|---|
| Adults 18 and over only | `terms-of-service.json` Eligibility (DOB at sign-up, only dates that show 18+); `privacy-policy.json:248` per checklist section 2; `ValidatesAdultBirthDate.php` per `referral-play-policy.md` section 3 item 9 | OK |
| Sign-in by one-time code to phone | `terms-of-service.json` Eligibility, last paragraph | OK |
| Create profile with photos, interests, city | Terms "Profiles, media and stories" and visible-fields list (profile handle, age, city, bio, interests, profile photo) | OK |
| Browse members, send an interest | Terms "What LUVZY provides" (profile browsing, interests); `a2-copy-review.md` 1.3 | OK |
| "When two members like each other, they match" | Owner brief and `a2-copy-review.md` 1.4 ("interest/like matching"). Not found in the Terms text. | CONFIRM (exact matching rule) |
| Chat with members | Terms "Messages, interests and interactions" | OK |
| Chat packs of 20 messages, price shown first | Terms "Chat packs" (pack has 20 messages; the pack price is debited at the 20th message); "price shown before checkout" in Terms "Coins" | OK |
| One-to-one audio and video calls, per-minute rate shown before call | Terms "Video calls and introductions" (rate shown before a call starts; per started minute) | OK |
| Calls are available in the Android app (web hands off to app) | Owner brief only. Not re-checked here. The description does not state this. | CONFIRM if the owner wants it stated |
| Virtual gifts during calls, price shown | Owner brief; `owner-decisions.md` (SEC-M-06, 50 gifts per call). The Terms text does not mention gifts (searched). | CONFIRM (add gifts to the Terms) |
| Stories | Terms "Profiles, media and stories"; `a2-copy-review.md` story reports | OK |
| Random call | `app_text.dart` ("Start a random call?", "MEET SOMEONE NEW"); `owner-decisions.md` A4 (keep secondary) | OK (owner may remove the bullet; see section 8) |
| Spotlight (members can buy featured placement) | Owner brief; `owner-decisions.md` A1 lists Spotlight. The Terms text does not mention it (searched). | CONFIRM (add to the Terms; owner decides whether to list it) |
| Coin purchases by members are final and non-refundable | Terms "Coins" table: "Coin purchases by members are final and non-refundable, except where requir[ed by law]" | OK |
| No statement on how coins are bought | Payments BLOCKED - OWNER RESERVED PAYMENT VERIFICATION | OK (left out on purpose) |
| Hosts are reviewed by the team before earning | Terms: withdrawal needs a "verified" account; "our team must verify" the bank account; `host-earnings-verification.md` | CONFIRM (exact host verification steps, before using the word "reviewed") |
| Host receives a share of coins spent on chats, calls and gifts | Terms "What LUVZY provides" and Host Terms ("a share of the Coins other members spend on paid chats and calls"); gifts share per `luvzy-call-gift-rules` memory (host plan %) | CONFIRM (Terms mention chats and calls only, not gifts) |
| Host can request withdrawal at a minimum, reviewed by team | Terms Host section (minimum currently INR 500; each request reviewed by the team; bank transfer). The listing gives no figure. | OK |
| Paid chat or call is paid time and conversation, no promise of relationship | Terms "What LUVZY provides", third paragraph | OK |
| Report or block any member | `StoreUserReportRequest.php:15-28`; Terms "Respect, consent and safe behaviour"; `a2-copy-review.md` section 3.3. Call-specific report route was UNVERIFIED there. | OK for profile and chat; CONFIRM for calls |
| Prohibited content list | Terms "Respect, consent and safe behaviour"; Community Guidelines | OK |
| Verification mark is not a guarantee | Terms ("a profile or platform verification indicator is not a guarantee of identity, character or safety") | OK |
| LUVZY does not record calls; third-party service carries audio and video | Terms "Video calls and introductions" (does not record; Agora) | OK |
| Camera and microphone used only for calls | Permission list in checklist section 9; prominent disclosure to be verified (answer/10144311) | CONFIRM |
| Delete account in app and on the website | Terms "Suspension, termination and account deletion" (in-app Delete account in My profile; website /delete-account); `faq.json` | OK. Note: web signed-out deletion was "non-functional" in earlier compliance (AUD-010). Confirm it works before submission. |
| No referral, no earning promises, no "safe" or "secure" claims | Not present in section 4.1 | OK |

---

## 7. Reviewer disclosure (do not hide functionality)

The listing leaves out the referral program on purpose. Reviewers must be told.
- Use the reviewer-note wording in `referral-play-policy.md` section 5. Owner edits it. It states who can refer, the INR 500 spend condition, 500 bonus coins, no cash value, caps and reversal, and where to find the screen.
- Login for reviewers: see `play-reviewer-access.md` (being written; does not exist yet when this draft was written). Put the phone number and access method only in the Console form, never in a repo document.
- Also tell reviewers in the same note: members pay coins for chats, calls and gifts; hosts receive a share and can withdraw to a bank account after team review; random call exists; calls are Android-app only. This matches the "do not hide actual functionality" requirement.
- The Terms and Privacy Policy do not yet describe the referral program (`referral-play-policy.md` section 4, items 1 and 2; status NOT DONE). Fix before submission so the app, the reviewer note and the legal text agree.

---

## 8. OWNER DECISIONS

1. **Category.** Dating (recommended, matches the earlier owner decision) or Social. Confirm in writing with Play Support if certainty matters.
2. **Title.** `LUVZY: Chat and Video Calls` (recommended), `LUVZY: Talk and Connect`, or `LUVZY`.
3. **"Companionship" wording.** Option 1 (leave out, recommended) or option 2 (use once with the disclaimer). Apply the same choice to the Terms and the Dating declaration.
4. **Host earnings in the listing.** The recommended text states the business model neutrally (hosts get a share; withdrawals are reviewed), with no figures and no earning promise. Alternatives: remove the HOSTS paragraph (higher risk of a "hidden model" finding, and `a2-copy-review.md` and the checklist both advise keeping it) or add detail (not recommended).
5. **Screenshot source.** Demo build, demo accounts with licensed or synthetic people, or mockups. Confirm FLAG_SECURE handling with the app engineer.
6. **Optional bullets.** Keep or drop random call, Spotlight and "match" wording. Dropping random call lowers risk under answer/16302250 and answer/17134731.
7. **Terms gaps.** Add gifts, Spotlight and (if kept) matching to the Terms so every listing claim has a legal source. Add the referral rules to the Terms and Privacy Policy.
8. **Android-only calls.** State it in the listing or not. Not stated in this draft.
9. **Payment wording.** Add a sentence about where coins are bought only after the billing decision (BLOCKED - OWNER RESERVED PAYMENT VERIFICATION).

---

## 9. Character counts (checked with a script, 2026-12-22)

- Title recommended `LUVZY: Chat and Video Calls`: 27
- Title `LUVZY: Talk and Connect`: 23
- Short A: 73
- Short B: 73
- Short C: 77
- Full description (section 4.1): 2311 of 4000

---

## 10. Sources used

`a2-copy-review.md` (sections 1.1 to 1.5, 4); `play-console-submission-checklist.md` (sections 1, 2, 12, 13); `referral-play-policy.md` (sections 1, 4, 5); `google-play-compliance.md` (sections 1, 2, 4); `owner-decisions.md`; `resources/documents/terms-of-service.json`, `privacy-policy.json`, `community-guidelines.json`, `faq.json`; `luvzy-app/lib/core/text/app_text.dart:1864` and `luvzy-website/src/text/generated/en.json:1108` (hero "A PRIVATE SPACE TO CONNECT"). Not verified: current app screens, FLAG_SECURE usage, whether `play-reviewer-access.md` exists yet.
