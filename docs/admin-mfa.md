# Admin two-factor authentication (MFA): operations runbook

Every administrator needs a TOTP authenticator (RFC 6238, 6 digits, 30 seconds) after the password. A password alone
never opens the admin panel, and neither does a "remember me" cookie.

## Switches

| Setting | Effect |
| --- | --- |
| `ADMIN_MFA_ENFORCED` | Works **only when `APP_ENV` is `local` or `testing`**. Every other environment enforces MFA whatever the value. |
| `ADMIN_MFA_ISSUER` | Name shown in the authenticator app. |
| `config/admin.php` `mfa.recent_minutes` | How long a passed check counts as "recent" for step-up (10 minutes). |

`php artisan security:check-deployment --assume-production` fails when MFA would not be enforced (for example
`ADMIN_MFA_ENFORCED=false` together with `APP_ENV=local` on a server). Outside local and testing it prints a warning that the
flag is ignored.

## Enrolment (first sign in)

1. The administrator signs in with email and password. With no MFA set up they land on `/admin/mfa/setup` and nothing else opens.
2. They scan the QR code (or type the key shown under it) into an authenticator app, then enter the first 6-digit code.
   The key is created for **that browser session only** and kept encrypted in the session; it is written to the administrator
   only when the first valid code is entered. Someone else who signs in with the same password gets a key of their own, so
   a key copied from another session is useless once the real person has confirmed. Every view of the setup page is audited
   (`admin.mfa.setup_viewed`; `admin.mfa.enrolment_started` when a new key is made). Confirming first wins: a second session
   that confirms afterwards is refused. A leftover unconfirmed key in the database is removed on the next setup view.
3. The panel shows 10 **recovery codes once**. They must tick "saved" before the panel opens. The codes are stored only as
   keyed hashes and cannot be shown again; regenerate them from **Security** if they are lost (needs a recent MFA check).

Every later sign in goes through `/admin/mfa/challenge` (authenticator code, or one recovery code). A password-only session
opened while the account was not enrolled, when the person has since enrolled elsewhere, is sent to the challenge instead of
being signed out; a verified session whose enrolment changed (reset) is still ended.

**Alerts on enrolment changes.** The panel has no email or in-app notification channel for administrators, so these go to
the audit log and the application log: enrolment completion writes `admin.mfa.enrolment_confirm` and a `notice` line "Admin
MFA enrolment completed"; a reset (panel or CLI) writes `admin.mfa.reset` and a `warning` line "Admin MFA reset". Point log
alerting at both.

## Step-up on sensitive actions

Money, access-control, configuration and export actions need an MFA check from the last 10 minutes
(`admin.mfa.recent` middleware). Without it the admin is sent to `/admin/mfa/confirm`, enters a code (or a recovery code) and
returns to the page they came from. The action itself is not replayed: they repeat it.

The permission check runs first, so an administrator who lacks the permission gets 403, not a code prompt.

Routes with step-up: payment refund, reconcile, export, webhook replay and all payment monitoring actions (alerts,
restrictions, discrepancies and repair); withdrawal status change and the bank details lookup; wallet adjustments; member coin
spending, earnings hold, host plan and member export; coin packages (create, reorder, update); coin economy settings and
expenses; host plans (create, settings, update, delete); spotlight settings and booking cancellation; administrator role
assignment, role permissions and MFA reset; recovery code regeneration; App Settings (version, migration, maintenance and
website banner saves). A test (`AdminMfaTest`) fails when a new `admin.*`
route is added without the MFA check, and when one of these loses its step-up.

## Brute-force protection

- 5 wrong codes a minute per administrator and IP address.
- 10 wrong codes in 15 minutes per administrator **whatever the IP address**, then the administrator's codes are locked for
  15 minutes, doubling with every further lockout within 24 hours (up to 24 hours). A success clears the counters.
- A slow-guessing cap of 30 attempts per administrator in 24 hours (`mfa.max_attempts_24h`) locks the account the same way.
  From 15 attempts in 24 hours (`mfa.alert_attempts_24h`) a `warning` line "many failed codes ... in 24 hours" is logged.
  A success clears this counter too.
- An attempt is counted before the code is checked, so parallel requests cannot try more codes than the limit. Requests
  crossing the limit together record one lockout and raise the lockout level one step; the counter is left to decay.
- A lockout writes the audit event `admin.mfa.locked` and a `warning` log line "Admin MFA lockout". Point your log alerting
  at that line. The screen only says "Too many attempts. Try again later."
- Lift a lock without resetting MFA: `php artisan admin:mfa-unlock person@example.com` (asks for confirmation, `--force`
  skips it; audited as `admin.mfa.unlocked`). An MFA reset (panel or CLI) also clears the lock, the lockout level and every
  attempt counter of that administrator, including the per-IP ones.
- Note the trade-off: someone who knows an administrator's password can lock that administrator out of MFA for a while. A
  super admin can still sign in, and the CLI reset below works.

## Lost authenticator or recovery codes

**In the panel (super admin or an administrator with the `admins.mfa.reset` permission):** Administrators, then
"Reset MFA" for the person, with a written reason (10 characters at least). It needs a recent MFA check by the
person resetting. Rules:

- You cannot reset your own MFA.
- Only a super admin can reset a super admin's MFA (same rule as role assignment).
- The reset removes the secret and recovery codes, rotates the remember token, and ends every session of that person:
  verified sessions and also password-only sessions opened before the reset. The person enrols again at the next sign in.

**From the server (break-glass, works when every super admin is locked out):**

```
php artisan admin:mfa-reset person@example.com           # asks for confirmation
php artisan admin:mfa-reset person@example.com --force   # no prompt
```

Both paths write an `admin.mfa.reset` audit event with the reason.

### Trust on first use (TOFU) risk

After a reset the next person to sign in with that account and password enrols **their** device. The reset therefore
proves nothing about who they are: identify the person out of band (a call, in person) before resetting, and have them
enrol straight away. If the password may also be compromised, change the password first (a password change signs every
session out) and then reset MFA.

## APP_KEY rotation

Recovery codes are stored as `HMAC-SHA256(code, APP_KEY)`, and the TOTP secret is encrypted with the application key.
Rotating `APP_KEY` without keeping the old key therefore makes recovery codes stop matching and the secrets unreadable.

- Keep the old key in `APP_PREVIOUS_KEYS` while you rotate: encrypted secrets keep decrypting (Laravel tries the previous
  keys). **Recovery code hashes do not**: the hash uses only the current key, so after any rotation every administrator must
  regenerate their recovery codes (Security, "Regenerate recovery codes") and the old ones are void.
- If secrets were lost, reset MFA with `admin:mfa-reset` and have each person enrol again.
- Plan a rotation as: announce, rotate with `APP_PREVIOUS_KEYS` set, have every administrator regenerate recovery codes
  the same day.

## Other protections worth knowing

- Admin pages are kept in the browser history encrypted; the history is cleared on sign out, after each MFA check and when
  recovery codes are acknowledged. MFA setup, recovery code, Security and bank detail responses are sent with
  `Cache-Control: no-store, private`.
- The admin realtime channel (`private-Admin.ContactRequests`) only authorises sessions that passed MFA.
- Sign in remembers the page the administrator asked for (full page visits only) and returns there after the check;
  only same-origin `/admin` paths are accepted.
