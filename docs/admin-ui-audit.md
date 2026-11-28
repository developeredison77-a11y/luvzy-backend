# Luvzy admin UI audit — 2026-11-16

## Scope and inventory

Routes were enumerated from Laravel's registered `admin` routes and matched to the 24 existing `resources/js/pages/Admin/**/*.tsx` page components. The page inventory below is complete for this checkout; action endpoints and non-page GET routes are not counted as pages. No Cities page or navigation entry remains in this source tree.

| Page | Route | Review status |
| --- | --- | --- |
| Dashboard | `/admin/dashboard` | Authenticated browser + 7 viewport widths |
| Administrators | `/admin/administrators` | Authenticated browser + 7 viewport widths |
| Audit log | `/admin/audit-logs` | Authenticated browser + 7 viewport widths |
| Coin packages | `/admin/coin-packages` | Authenticated browser + 7 viewport widths; empty catalog |
| Coin package details | `/admin/coin-packages/{package}` | Not exercised; no package records available |
| Coin economy & revenue | `/admin/coin-economy` | 403 for the authenticated admin; permission-limited |
| Host plans | `/admin/host-plans` | Authenticated browser + 7 viewport widths; details and create dialog checked |
| Notification templates | `/admin/notification-templates` | Authenticated browser + 7 viewport widths; draft/campaign dialogs checked |
| User reports | `/admin/reports` | Authenticated browser + 7 viewport widths; no report records |
| User report details | `/admin/reports/{report}` | Not exercised; no report records available |
| Stories | `/admin/stories` | Authenticated browser + 7 viewport widths; no story records |
| Story details | `/admin/stories/{story}` | Not exercised; no story records available |
| Story reports | `/admin/story-reports` | Authenticated browser + 7 viewport widths; no report records |
| Story report details | `/admin/story-reports/{report}` | Not exercised; no report records available |
| Users | `/admin/users` | Authenticated browser + 7 viewport widths |
| User details | `/admin/users/{user}` | Authenticated browser at 375, 768, 1440px |
| Edit user | `/admin/users/{user}/edit` | Authenticated browser at 375, 768, 1440px |
| Wallets | `/admin/wallets` | Authenticated browser + 7 viewport widths; no wallet records |
| Wallet details | `/admin/wallets/{wallet}` | Not exercised; no wallet records available |
| Withdrawals | `/admin/withdrawals` | Authenticated browser + 7 viewport widths; no withdrawal records |
| Withdrawal details | `/admin/withdrawals/{withdrawal}` | Not exercised; no withdrawal records available |
| Administrator sign in | `/admin/login` | Browser checked at all requested viewport widths |
| Password recovery | `/admin/password/forgot` | Browser rendered at 375px and 430px |
| Password reset | `/admin/password/reset/{token}` | Source reviewed; no reset token available for browser QA |

## Audit findings and changes

- Source scan covered all 24 pages (99 page-level button elements). 90 buttons did not declare a cursor utility even though they were enabled action controls. Added semantic, scoped cursor rules so enabled buttons, links, and ARIA buttons show a pointer and disabled buttons show a not-allowed cursor. This covers pages under `AdminLayout`, the three authentication pages, and portaled admin dialogs.
- Global focus-visible styling previously covered buttons, links, and inputs. Extended it to selects, textareas, and ARIA button/menu-item controls.
- Kept existing page-specific violet, neutral, and danger styles; form handlers, navigation, request payloads, validation, permissions, and financial actions were not changed.
- Source inspection found no non-semantic clickable `div`/`span` controls in Admin page components. Existing dialogs remain native `<dialog>` elements and use their current focus/close behavior.
- No frontend test script exists in `package.json`. TypeScript and the Vite production build are the available automated frontend checks.

## Browser QA

An authorized administrator signed in to the local app using an isolated Playwright context. No credentials or user profile details are retained in this report.

- Twelve accessible list pages were checked at 375, 430, 768, 1024, 1280, 1440, and 1920 CSS px: Dashboard, Administrators, Audit Logs, Host Plans, Coin Packages, Notification Drafts, User Reports, Stories, Story Reports, Users, Wallets, and Withdrawals. All had no horizontal overflow and no visible actionable controls below 32px.
- User details and edit screens were checked at 375, 768, and 1440px. Neither overflowed; visible form actions were 36–44px high. Forms were not submitted.
- Host Plan, Coin Package, Notification Draft, and Campaign dialogs were opened and dismissed without submission at 375px. Each fit the viewport; Escape closed each dialog. Host plan details expanded correctly. Mobile navigation opened and closed without horizontal overflow.
- Desktop (1440px) and mobile (375px) screenshots of Host Plans were visually inspected and then removed. No screenshot containing user profile data was retained.
- Coin Economy returned HTTP 403 for this admin account. Two browser console errors correspond to that expected permission denial. No permission or authorization behavior was changed.
- Detail routes for coin packages, user reports, stories, story reports, wallets, and withdrawals had no available records to inspect. Password reset had no test token. These data-dependent states remain unverified in browser.
- No destructive, financial, or record-changing actions were submitted. List pages with empty datasets were reviewed in their actual empty state.

The earlier unauthenticated login/recovery checks remain applicable. This browser pass covers all currently accessible list pages and the available user detail/edit routes; it does not claim unavailable record-specific pages or the 403-protected Coin Economy page were visually verified.
## Screenshot follow-up — Export CSV button

- The supplied Users-page screenshot showed the Export CSV label wrapping and appearing clipped. The header sets the button to `w-auto` at the `sm` breakpoint, while its parent also contains a non-wrapping database note. As a flex item the button could shrink below the combined icon/label/padding width.
- The button now uses `sm:flex-none sm:whitespace-nowrap`; at mobile it remains full-width. A browser fixture using the page's header structure and loaded production CSS reproduced the old layout at 768px: 119px wide with a two-line label. The fix measured 141px wide with a single label line; mobile checks at 375px and 430px remained full-width and one-line, with no horizontal overflow.
- The later authenticated browser pass checked the actual Users page at all seven responsive widths; it had no horizontal overflow or undersized visible actions. The layout-matched CSS fixture also confirmed the Export CSV label stays on one line at 768px.
- Follow-up source scan covered all 99 page-level buttons: it found one click-handled pagination button without an explicit type and no non-semantic clickable targets. The history pagination control now declares `type="button"`.


## Authenticated admin follow-up — 2026-11-16

- Replaced the previous “no admin test session” limitation with results from the authorized isolated admin browser session.
- The route inventory now distinguishes pages checked, pages blocked by permission, and record-specific pages unavailable because local data was empty.
- Confirmed the 403 on Coin Economy is account authorization behavior, not a layout failure; account permissions were not changed.
