# Google Play reviewer access (prepared, NOT enabled)

Status: implemented, tested in the test environment, **disabled by default and not enabled anywhere**. No production
authentication exception exists until the owner explicitly approves and sets the environment values below.

## What it is

Production login is an SMS OTP. Google Play reviewers cannot receive SMS for a number they do not own, so a narrow,
temporary, audited exception is available for one or two pre-created reviewer accounts. It is not a universal OTP, not a
shared bypass, and not a hardcoded value: the code is supplied only through server environment (as a hash) and only to
Google in the Play Console "App access" field.

## How it works

Code: `App\Services\Auth\OtpChallengeService` (login only). Config: `config/auth.php` block `play_reviewer`.

The reviewer path is used only when ALL of these hold:

1. `PLAY_REVIEWER_LOGIN_ENABLED=true`.
2. `PLAY_REVIEWER_LOGIN_EXPIRES_AT` is an ABSOLUTE ISO-8601 date-time WITH an offset or `Z`, for example
   `2027-01-15T18:00:00+05:30`, in the future and at most 30 days ahead. Anything else is inactive at runtime and fails the
   deployment check: no expiry, relative values (`+7 days`, `tomorrow`; they would never expire), date-only
   (`2027-01-15`), no offset (`2027-01-15T18:00:00`), impossible dates, a value more than 30 days ahead.
3. `PLAY_REVIEWER_CODE_HASH` is set, and fewer than 20 wrong reviewer codes were entered in total since this hash was
   configured (see the global cut-off below).
4. The phone is in `PLAY_REVIEWER_PHONES` (comma-separated; `+91XXXXXXXXXX`, spaces and dashes tolerated).
5. An existing account with `status = active` owns that phone. A listed phone with no account, or a suspended or closed
   account, gets the ordinary flow (real SMS, registration) and no special path.

Then: requesting a login code sends no SMS and generates no code (the stored challenge hash is of an unguessable
placeholder). Verifying accepts the code only if `Hash::check(code, PLAY_REVIEWER_CODE_HASH)`. Conditions are re-checked at
verify time, so reaching the expiry (or switching the flag off) between request and verify blocks the sign-in.

Unchanged for everyone, reviewers included: challenge expiry (5 minutes), 5 attempts per challenge, per (phone, IP)
10 verification attempts per 24 h, per-phone brake (after 10 wrong guesses in 24 h each wrong guess voids its challenge
and verification is limited to one per 60 s), hourly code cap per phone (10), route throttles
(`customer-otp-request`, `customer-otp-verify`: 10 verifies per 10 min per phone and IP, 30 per IP). Ordinary phones:
completely unaffected; the reviewer code does not work for them, when the feature is off, expired, or missing a hash
(covered by tests). Phone-link, account deletion and registration never use the reviewer code.

The client screens already accept it: the OTP field in the app and website takes any 6 digits (server rule
`^\d{6}$`), so **the reviewer code must be exactly 6 digits**. No app or website change is needed.

## Threat model

- Brute force: 6-digit code = 1,000,000 values. One IP gets 10 wrong guesses per phone per day. Across many IPs, the
  per-phone brake caps the rate at roughly one guess per challenge, and at most 10 challenges per hour, so about 250
  guesses per day at the very most (about 0.025 percent per day; under 1 percent over the whole 30-day maximum
  window). Rotate the code (new hash) between review rounds. Use a random code, not a pattern.
- Global cut-off: every wrong reviewer code (any phone, any IP) is counted in the cache under a key derived from the
  configured hash. After 20 in total the reviewer path switches itself off (ordinary SMS login resumes for that phone) and
  one `Log::warning` is written (last 4 phone digits only). Rotating the code (new hash) starts a new count; the counter is
  also lost if the cache is flushed. This caps the whole brute-force budget at 20 guesses in 1,000,000 (0.002 percent).
- Residual risk, accepted: response time differs slightly between the reviewer path and the ordinary path (a bcrypt check
  only on the reviewer path), so an attacker could in theory tell that a phone is on the allowlist. No response-time
  padding was added; the account is a throwaway reviewer account and the list holds one or two phones.
- Allowlist: only the listed phones, only if an active account exists. Cannot be used to sign in as any other member.
- Expiry: mandatory, at most 30 days ahead (the deployment check fails otherwise). Switch it off after approval.
- Secrets: only the bcrypt/argon hash is in the environment; the plain code is never stored, logged or committed. If the
  `.env` leaks, the hash still has to be cracked (6 digits is weak against offline cracking; this is why expiry and
  rotation matter, and why the code is given to Google only, then rotated).
- Audit: every reviewer challenge (`Log::notice`), successful sign-in (`Log::notice`) and wrong code (`Log::warning`) is
  logged with user id and the last 4 phone digits only (never the code, the hash or the full phone). Ordinary users'
  SMS send log is untouched.
- Blast radius: the reviewer account sees what any member sees. Real members' public profiles are visible to any
  member (inherent to the app). Keep the account free of real personal data and money.

## Recommended reviewer accounts (owner creates them)

- One boy (customer) account created by normal sign-up on a number the owner controls, or via admin.
- Optionally one verified host (girl) account that has accepted the host terms, so reviewers can see the host side.
- No payout/bank account on either. No real name, photo or contact details.
- A small coin balance only if the owner approves it, granted by an audited admin adjustment in production.
- No payment, withdrawal or commission behaviour is changed or restricted for these accounts. In live payment mode any
  coin purchase by a reviewer is a real charge (owner decision: tell Google not to buy, or leave the balance granted so
  no purchase is needed). Withdrawals need a payout account, which the account does not have.

## Owner steps (only after explicit approval)

1. Create the reviewer account(s) (above) and note the exact phone(s) in `+91XXXXXXXXXX` form.
2. Choose a random 6-digit code. Do not reuse a real OTP or a simple pattern.
3. On the server, generate the hash (do not commit it, do not paste the plain code anywhere else):
   `php artisan tinker --execute="echo Hash::make('<code>');"`
4. Set the four variables in the server `.env`. Quote the hash with single quotes (it contains `$`):
   - `PLAY_REVIEWER_LOGIN_ENABLED=true`
   - `PLAY_REVIEWER_PHONES=+91XXXXXXXXXX`
   - `PLAY_REVIEWER_CODE_HASH='$2y$12$...'`
   - `PLAY_REVIEWER_LOGIN_EXPIRES_AT=2027-01-15T18:00:00+05:30` (absolute date-time with offset, at most 30 days ahead; the review window plus a margin)
5. `php artisan config:cache`, then `php artisan queue:restart`, then `php artisan security:check-deployment`. Expect a
   warning that the reviewer login is on and exit code 0. Any error line means do not proceed.
6. Give Google the phone and code only in Play Console, App access (login instructions). Do not put them in the repo, the
   store listing, tickets or chat.
7. After approval: set `PLAY_REVIEWER_LOGIN_ENABLED=false` (or remove the four variables), `php artisan config:cache`,
   re-run the deployment check, and rotate or delete the reviewer accounts.

## Reviewer login steps (text for the Play Console App access field)

App: open LUVZY, enter the reviewer phone number (10 digits, +91), tap Send code (no SMS arrives, this is expected),
enter the 6-digit reviewer code on the OTP screen, tap Verify. The account opens. Website: same on the sign-in page.
The code stays valid only until the expiry date; each request is valid for 5 minutes and 5 attempts.

## Limitations

- Only the listed accounts; no sign-up with the code (a number without an account follows the normal SMS flow).
- Works only while enabled and before the expiry; otherwise the ordinary SMS flow applies.
- 6 digits, shared with one party (Google); there is no per-session code. Rotate after each review round.
- Reviewer account is a normal account: live purchases would be real charges; real members' public profiles are visible.

## What the owner must provide

The reviewer phone number(s), the chosen 6-digit code (kept private, hashed on the server), the expiry date, approval to
enable it in production, approval for any coin balance grant, and confirmation of which account types to create.
Nothing else (no SMS provider change). Testing was done only on SQLite test environment; nothing was enabled in
production or staging.
