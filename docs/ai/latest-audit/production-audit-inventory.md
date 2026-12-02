# Production audit inventory — 2026-11-27 (admin rows updated 2026-11-29)

> 2026-12-01 payment continuation: scoped browser checks verified admin MFA setup/challenge, payment alert and discrepancy Resolve dialogs, and payout-details viewing with unauthenticated 401. These checks do **not** upgrade the 41 admin route rows or 35 website path rows to complete workflow PASS. No Android screen or Agora media scenario was verified on this Mac. The separate Razorpay Test Mode and MySQL financial results, including independent GitHub Actions run 46713432085 (60/1,336, zero skips), are in `razorpay-verification-matrix.md` sections 16.5–16.6. Overall release status remains NOT READY.

> 2026-11-28 continuation: route and screen statuses below have **not** been promoted by source review or focused unit/feature tests. An isolated MySQL wallet race pass and Agora REST request-shape fix are recorded in `production-audit-final.md`; no new browser page/control, Android device or live Agora media scenario has earned a runtime PASS. A high-severity admin password-reset session defect was reproduced and is under independent fix review.

Generated from active source and `php artisan route:list --json`. Presence is discovery only. Runtime status records only evidence obtained during this audit. PASS for a browser page means its stated loading or interaction scenario was exercised, not that every control on the page passed. BLOCKED legal pages render but remain draft; the delete-account page has an unfinished signed-out recovery path. All unmarked rows remain NOT TESTED for complete runtime behavior.

- Laravel routes: **215** total; **41** admin GET endpoints; **118** API endpoints.
- Website paths: **35** declared/standalone paths.
- Flutter route constants: **24**.

## Admin GET pages and read endpoints

| URI | Name | Middleware | Runtime |
|---|---|---|---|
| `admin` | `admin.home` | `web, Illuminate\Auth\Middleware\Authenticate:admin` | NOT TESTED |
| `admin/administrators` | `admin.administrators.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:admins.manage` | PASS |
| `admin/audit-logs` | `admin.audit.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:audit_logs.view` | PASS |
| `admin/calls` | `admin.calls.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:calls.view` | PASS |
| `admin/calls/{call}` | `admin.calls.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:calls.view` | NOT TESTABLE (no call/purchase/withdrawal data; paid calls gated, gateway excluded) |
| `admin/coin-economy` | `admin.coin-economy.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:coin_revenue.manage` | PASS |
| `admin/coin-packages` | `admin.coin-packages.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:coin_packages.manage` | PASS |
| `admin/coin-packages/{package}` | `admin.coin-packages.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:coin_packages.manage` | PASS |
| `admin/contact-requests` | `admin.contact-requests.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:support.manage` | PASS |
| `admin/contact-requests/{contactRequest}` | `admin.contact-requests.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:support.manage` | PASS (2026-11-29 browser workflow) |
| `admin/dashboard` | `admin.dashboard` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:dashboard.view` | PASS |
| `admin/host-plans` | `admin.host-plans.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:host_plans.manage` | PASS |
| `admin/login` | `admin.login` | `web` | PASS |
| `admin/notification-campaigns/recipient-count` | `admin.notification-campaigns.count` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:notifications.templates.manage` | PASS (2026-11-29 browser workflow) |
| `admin/notification-campaigns/recipients` | `admin.notification-campaigns.recipients` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:notifications.templates.manage` | PASS (2026-11-29 browser workflow) |
| `admin/notification-templates` | `admin.notification-templates.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:notifications.templates.manage` | PASS |
| `admin/password/forgot` | `admin.password.request` | `web` | PASS (2026-11-28 AUD-025 browser) |
| `admin/password/reset/{token}` | `admin.password.reset` | `web` | PASS (2026-11-28 AUD-025 browser) |
| `admin/payments` | `admin.payments.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:payments.view` | PASS |
| `admin/payments/{purchase}` | `admin.payments.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:payments.view` | NOT TESTABLE (no call/purchase/withdrawal data; paid calls gated, gateway excluded) |
| `admin/profile-image-reviews` | `admin.profile-image-reviews.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:users.profile.moderate` | PASS |
| `admin/profile-image-reviews/{user}/media` | `admin.profile-image-reviews.media` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:users.profile.moderate` | PASS (2026-11-29 browser workflow) |
| `admin/reports` | `admin.reports.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:reports.review` | PASS |
| `admin/reports/{report}` | `admin.reports.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:reports.review` | PASS (2026-11-29 browser workflow) |
| `admin/spotlight` | `admin.spotlight.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:spotlight.view` | PASS |
| `admin/spotlight/bookings/{booking}` | `admin.spotlight.bookings.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:spotlight.view` | PASS (2026-11-29 browser workflow) |
| `admin/stories` | `admin.stories.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:stories.view` | PASS |
| `admin/stories/settings` | `admin.stories.settings` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:stories.settings.manage` | PASS |
| `admin/stories/{story}` | `admin.stories.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:stories.view` | PASS (2026-11-29 browser workflow) |
| `admin/stories/{story}/media` | `admin.stories.media` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:stories.view` | PASS (2026-11-29 browser workflow) |
| `admin/story-reports` | `admin.story-reports.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:reports.review` | PASS |
| `admin/story-reports/{report}` | `admin.story-reports.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:reports.review` | PASS (2026-11-29 browser workflow) |
| `admin/users` | `admin.users.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:users.view` | PASS |
| `admin/users/{user}` | `admin.users.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:users.view` | PASS |
| `admin/users/{user}/edit` | `admin.users.edit` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:users.view, App\Http\Middleware\RequireAdminPermission:users.update, App\Http\Middleware\RequireAdminPermission:users.profile.view` | PASS |
| `admin/users/{user}/profile-image` | `admin.users.profile-image` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:users.view, App\Http\Middleware\RequireAdminPermission:users.profile.view` | PASS (2026-11-29 browser workflow) |
| `admin/wallets` | `admin.wallets.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:wallets.view` | PASS |
| `admin/wallets/{wallet}` | `admin.wallets.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:wallets.view` | PASS |
| `admin/withdrawals` | `admin.withdrawals.index` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:withdrawals.review` | PASS |
| `admin/withdrawals/{withdrawal}` | `admin.withdrawals.show` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:withdrawals.review` | NOT TESTABLE (no call/purchase/withdrawal data; paid calls gated, gateway excluded) |
| `admin/withdrawals/{withdrawal}/payout-details` | `admin.withdrawals.payout-details` | `web, Illuminate\Auth\Middleware\Authenticate:admin, App\Http\Middleware\RequireAdminPermission:withdrawals.review, App\Http\Middleware\RequireAdminPermission:withdrawals.approve` | NOT TESTABLE (no call/purchase/withdrawal data; paid calls gated, gateway excluded) |

## Website paths

| Path | Runtime |
|---|---|
| `/privacy-policy` | BLOCKED |
| `/terms-of-service` | BLOCKED |
| `/help` | PASS |
| `/community-guidelines` | BLOCKED |
| `/delete-account` | BLOCKED |
| `/` | PASS |
| `/welcome` | PASS |
| `/login` | PASS |
| `/register` | PASS |
| `/home` | PASS |
| `/featured-spotlight` | PASS |
| `/u/:id` | PASS |
| `/home/profile/:id` | PASS |
| `/discover` | PASS |
| `/explore` | PASS |
| `/profile/:id` | PASS |
| `/likes` | PASS |
| `/matches` | PASS |
| `/online` | PASS |
| `/chats` | PASS |
| `/chats/:id` | PASS |
| `/calls` | PASS |
| `/earnings` | PASS |
| `/wallet` | PASS |
| `/coin-packages` | PASS |
| `/host-plans` | PASS |
| `/premium` | PASS |
| `/notifications` | PASS |
| `/profile` | PASS |
| `/edit` | PASS |
| `/settings` | PASS |
| `/safety` | PASS |
| `/contact-us/:reference?` | PASS |
| `/verification-pending` | PASS |
| `*` | PASS |

## Flutter routes

| Route | Path | Runtime |
|---|---|
| `boot` | `/boot` | NOT TESTED |
| `welcome` | `/welcome` | NOT TESTED |
| `login` | `/login` | NOT TESTED |
| `register` | `/register` | NOT TESTED |
| `setup` | `/setup` | NOT TESTED |
| `home` | `/home` | NOT TESTED |
| `discover` | `/discover` | NOT TESTED |
| `explore` | `/explore` | NOT TESTED |
| `detail` | `/profile/:id` | NOT TESTED |
| `likes` | `/likes` | NOT TESTED |
| `matches` | `/matches` | NOT TESTED |
| `chats` | `/chats` | NOT TESTED |
| `thread` | `/chats/:id` | NOT TESTED |
| `calls` | `/calls` | NOT TESTED |
| `liveCall` | `/call/live` | NOT TESTED |
| `lounge` | `/lounge` | NOT TESTED |
| `earnings` | `/earnings` | NOT TESTED |
| `wallet` | `/wallet` | NOT TESTED |
| `notifications` | `/notifications` | NOT TESTED |
| `profile` | `/my-profile` | NOT TESTED |
| `editProfile` | `/my-profile/edit` | NOT TESTED |
| `settings` | `/settings` | NOT TESTED |
| `safety` | `/safety` | NOT TESTED |
| `help` | `/help` | NOT TESTED |

## API endpoints

| Method | URI | Name | Middleware | Runtime |
|---|---|---|---|
| `GET|POST|HEAD` | `api/broadcasting/auth` | `—` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember` | PASS |
| `POST` | `api/v1/account/deletion` | `api.account.deletion` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:5,60,account-deletion` | NOT TESTED |
| `POST` | `api/v1/agora/notifications` | `api.agora.notifications` | `api` | NOT TESTED |
| `POST` | `api/v1/app/auth/logout` | `—` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates` | NOT TESTED |
| `GET|HEAD` | `api/v1/app/auth/me` | `—` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates` | NOT TESTED |
| `POST` | `api/v1/app/auth/otp/request` | `api.app.auth.otp.request` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-otp-request` | NOT TESTED |
| `POST` | `api/v1/app/auth/otp/verify` | `api.app.auth.otp.verify` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-otp-verify` | NOT TESTED |
| `POST` | `api/v1/app/auth/phone/link/request` | `api.app.auth.phone.link.request` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-otp-request` | NOT TESTED |
| `POST` | `api/v1/app/auth/phone/link/verify` | `api.app.auth.phone.link.verify` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-otp-verify` | NOT TESTED |
| `POST` | `api/v1/app/auth/register` | `api.app.auth.register` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-auth` | NOT TESTED |
| `POST` | `api/v1/auth/login` | `—` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-auth` | NOT TESTED |
| `POST` | `api/v1/auth/logout` | `—` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates` | NOT TESTED |
| `GET|HEAD` | `api/v1/auth/me` | `—` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates` | NOT TESTED |
| `POST` | `api/v1/auth/register` | `—` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-auth` | NOT TESTED |
| `GET|HEAD` | `api/v1/calls` | `api.calls.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/calls` | `api.calls.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:10,1,calls-create` | NOT TESTED |
| `GET|HEAD` | `api/v1/calls/config` | `api.calls.config` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/calls/incoming` | `api.calls.incoming` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:60,1,calls-incoming` | NOT TESTED |
| `GET|HEAD` | `api/v1/calls/{call}` | `api.calls.show` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `DELETE` | `api/v1/calls/{call}` | `api.calls.hide` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:20,1,calls-hide` | NOT TESTED |
| `POST` | `api/v1/calls/{call}/accept` | `api.calls.accept` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:20,1,calls-action` | NOT TESTED |
| `POST` | `api/v1/calls/{call}/cancel` | `api.calls.cancel` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:20,1,calls-action` | NOT TESTED |
| `POST` | `api/v1/calls/{call}/end` | `api.calls.end` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:20,1,calls-action` | NOT TESTED |
| `POST` | `api/v1/calls/{call}/heartbeat` | `api.calls.heartbeat` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:30,1,calls-heartbeat` | NOT TESTED |
| `POST` | `api/v1/calls/{call}/reject` | `api.calls.reject` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:20,1,calls-action` | NOT TESTED |
| `POST` | `api/v1/calls/{call}/token` | `api.calls.token` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:20,1,calls-action` | NOT TESTED |
| `GET|HEAD` | `api/v1/chat/conversations` | `api.chat.conversations.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/chat/conversations` | `api.chat.conversations.open` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:12,1,chat-open` | NOT TESTED |
| `GET|HEAD` | `api/v1/chat/conversations/{conversation}` | `api.chat.conversations.show` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/chat/conversations/{conversation}/extensions` | `api.chat.extensions.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:6,1,chat-extension` | NOT TESTED |
| `GET|HEAD` | `api/v1/chat/conversations/{conversation}/messages` | `api.chat.messages.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/chat/conversations/{conversation}/messages` | `api.chat.messages.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:30,1,chat-send` | NOT TESTED |
| `PATCH` | `api/v1/chat/conversations/{conversation}/read` | `api.chat.conversations.read` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/chat/unread-count` | `api.chat.unread-count` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/documents/{document}` | `documents.show` | `api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home` | `api.website.home.show` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/active-girls` | `api.website.home.active-girls` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | FIXED AND VERIFIED |
| `PUT` | `api/v1/home/active-girls/{profileKey}/like` | `api.website.home.active-girls.like` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/active-girls/{profileKey}/photo` | `api.website.home.active-girls.photo` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:member-media` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/active-profiles` | `api.website.home.active-profiles` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `PUT` | `api/v1/home/active-profiles/{profileKey}/interest` | `api.website.home.active-profiles.interest` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `PUT` | `api/v1/home/active-profiles/{profileKey}/like` | `api.website.home.active-profiles.like` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/active-profiles/{profileKey}/photo` | `api.website.home.active-profiles.photo` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:member-media` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/explore` | `api.website.home.explore` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/favorites` | `api.website.home.favorites` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | FIXED AND VERIFIED |
| `PUT` | `api/v1/home/interactions/{target}` | `api.website.home.interaction` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/likes-received` | `api.website.home.likes-received` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/home/posts` | `api.website.home.posts.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `PATCH` | `api/v1/home/presence` | `api.website.home.presence` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `PATCH` | `api/v1/home/profile` | `api.website.home.profile.update` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/home/profile/photo` | `api.website.home.profile.photo.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:6,1,profile-photo` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/profile/photo/status` | `api.website.home.profile.photo.status` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/profiles/{member}` | `api.website.home.profile` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/profiles/{user}/photo` | `api.website.home.profile-photo` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:member-media` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/random-call-profiles` | `api.website.home.random-call-profiles` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/random-call-profiles/{profileKey}/photo` | `api.website.home.random-call-profile-photo` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:member-media` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/stories` | `api.website.home.stories.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:story-feed` | NOT TESTED |
| `POST` | `api/v1/home/stories` | `api.website.home.stories.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:story-upload` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/stories/mine` | `api.website.home.stories.mine` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/stories/settings` | `api.website.home.stories.settings` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/stories/{story}` | `api.website.home.stories.show` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `DELETE` | `api/v1/home/stories/{story}` | `api.website.home.stories.destroy` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/stories/{story}/comments` | `api.website.home.stories.comments.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/home/stories/{story}/comments` | `api.website.home.stories.comments.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:story-comment` | NOT TESTED |
| `DELETE` | `api/v1/home/stories/{story}/comments/{comment}` | `api.website.home.stories.comments.destroy` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/stories/{story}/comments/{comment}/replies` | `api.website.home.stories.replies.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/home/stories/{story}/comments/{comment}/replies` | `api.website.home.stories.replies.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:story-comment` | NOT TESTED |
| `GET|HEAD` | `api/v1/home/stories/{story}/media` | `api.website.home.story-media` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:member-media` | NOT TESTED |
| `PUT` | `api/v1/home/stories/{story}/reaction` | `api.website.home.stories.reaction` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:story-reaction` | NOT TESTED |
| `POST` | `api/v1/home/stories/{story}/reports` | `api.website.home.stories.reports.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:story-report` | NOT TESTED |
| `POST` | `api/v1/home/stories/{story}/view` | `api.website.home.stories.view` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:story-view` | NOT TESTED |
| `POST` | `api/v1/host-terms/acceptance` | `api.host-terms.accept` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:10,1,host-terms-accept` | NOT TESTED |
| `GET|HEAD` | `api/v1/host/earnings/chart` | `api.host.earnings.chart` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/host/earnings/overview` | `api.host.earnings.overview` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/host/earnings/statistics` | `api.host.earnings.statistics` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/host/earnings/transactions` | `api.host.earnings.transactions` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/host/payout-account` | `api.host.payout-account.show` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/host/payout-account` | `api.host.payout-account.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:6,1,host-payout-account` | NOT TESTED |
| `GET|HEAD` | `api/v1/host/plans` | `api.host-plans.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/host/plans/current` | `api.host-plans.current` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `PUT` | `api/v1/host/plans/selection` | `api.host-plans.select` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:6,1,host-plan-select` | NOT TESTED |
| `POST` | `api/v1/host/withdrawals` | `api.host.withdrawals.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:6,1,host-withdrawal` | NOT TESTED |
| `GET|HEAD` | `api/v1/host/withdrawals` | `api.host.withdrawals.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/host/withdrawals/eligibility` | `api.host.withdrawals.eligibility` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `PATCH` | `api/v1/notification-preferences` | `—` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/notifications` | `—` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `PATCH` | `api/v1/notifications/read-all` | `—` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `PATCH` | `api/v1/notifications/{notification}/read` | `—` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/payments/razorpay/webhook` | `api.payments.razorpay.webhook` | `api, Illuminate\Routing\Middleware\ThrottleRequests:120,1,razorpay-webhook` | NOT TESTED |
| `GET|HEAD` | `api/v1/safety/blocked` | `api.safety.blocked.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `DELETE` | `api/v1/safety/blocked/{user}` | `api.safety.blocked.destroy` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/safety/reports` | `api.safety.reports.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:10,60,safety-reports` | NOT TESTED |
| `GET|HEAD` | `api/v1/spotlight` | `api.website.spotlight.settings` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/spotlight/availability` | `api.website.spotlight.availability` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/spotlight/bookings` | `api.website.spotlight.bookings.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:6,1,spotlight-booking` | NOT TESTED |
| `GET|HEAD` | `api/v1/spotlight/bookings` | `api.website.spotlight.bookings.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/spotlight/bookings/{booking}/photo` | `api.website.spotlight.photo` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:member-media` | NOT TESTED |
| `GET|HEAD` | `api/v1/spotlight/current` | `api.website.spotlight.current` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/spotlight/quote` | `api.website.spotlight.quote` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:30,1,spotlight-quote` | NOT TESTED |
| `GET|HEAD` | `api/v1/support/requests` | `api.support.requests.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/support/requests` | `api.support.requests.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:5,1,support-request` | NOT TESTED |
| `GET|HEAD` | `api/v1/support/requests/{supportRequest}` | `api.support.requests.show` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/support/requests/{supportRequest}/messages` | `api.support.messages.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:10,1,support-send` | NOT TESTED |
| `PATCH` | `api/v1/support/requests/{supportRequest}/read` | `api.support.requests.read` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/wallet` | `api.wallet.show` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/wallet/demo-purchases` | `api.wallet.demo-purchases.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:10,1,wallet-orders` | NOT TESTED |
| `GET|HEAD` | `api/v1/wallet/orders` | `api.wallet.orders.index` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/wallet/orders` | `api.wallet.orders.store` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:10,1,wallet-orders` | NOT TESTED |
| `GET|HEAD` | `api/v1/wallet/orders/{order}` | `api.wallet.orders.show` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/wallet/orders/{order}/failure` | `api.wallet.orders.failure` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/wallet/orders/{order}/verify` | `api.wallet.orders.verify` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api, Illuminate\Routing\Middleware\ThrottleRequests:20,1,wallet-verify` | NOT TESTED |
| `GET|HEAD` | `api/v1/wallet/packages` | `api.wallet.packages` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `GET|HEAD` | `api/v1/wallet/transactions` | `api.wallet.transactions` | `api, Illuminate\Auth\Middleware\Authenticate:sanctum, App\Http\Middleware\EnsureActiveMember, App\Http\Middleware\EnsureVerifiedMember, App\Http\Middleware\BroadcastMemberPageUpdates, Illuminate\Routing\Middleware\ThrottleRequests:api` | NOT TESTED |
| `POST` | `api/v1/website/auth/otp/request` | `api.website.auth.otp.request` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-otp-request` | NOT TESTED |
| `POST` | `api/v1/website/auth/otp/verify` | `api.website.auth.otp.verify` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-otp-verify` | NOT TESTED |
| `POST` | `api/v1/website/auth/phone/link/request` | `api.website.auth.phone.link.request` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-otp-request` | NOT TESTED |
| `POST` | `api/v1/website/auth/phone/link/verify` | `api.website.auth.phone.link.verify` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-otp-verify` | NOT TESTED |
| `POST` | `api/v1/website/auth/register` | `api.website.auth.register` | `api, Illuminate\Routing\Middleware\ThrottleRequests:customer-auth` | NOT TESTED |

## Roles and workflow map

- Roles evidenced in source: guest; member `boy`; member `girl`/host; verified, pending, suspended and blocked states; admin role permissions. Verify each state through tests or isolated sessions before marking PASS.
- Critical workflows: OTP registration/login; host verification/terms; discover, like, follow, stories and moderation; chat and entitlements; Agora calls/billing; wallet and host earnings; spotlight; notifications; account deletion; admin management and audit.
- Dependencies: React uses session-based Laravel API, Flutter uses Sanctum token API; both use Laravel Reverb/Echo for realtime and Agora tokens minted by backend for calls. Confirm runtime topology before release.
- Payment gateway and payout provider integrations are excluded by request; internal wallet, transaction and earnings logic remains in scope.
