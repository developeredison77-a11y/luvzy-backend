# API security matrix — 2026-12-17 round

Every route's guards, generated mechanically, followed by the agent review verdict per endpoint group. Findings: `issues.md` (SEC-M-*, SEC-A-*). Earlier per-route evidence for the 118 routes of November: `api-coverage-matrix.md`.

## Review verdict per endpoint group (source review, 2026-12-17)

| Group | Expected guard | Actual (verified by source review) | Verdict |
|---|---|---|---|
| Chat `/chat/*` | participant only, eligible boy-girl pair, blocks, chat switch, locks for money | `assertParticipant`, `authorizedConversation`, `assertEligiblePair`, `assertNoChatBlock`, `assertChatOn`; row locks; idempotency keys | PASS |
| Chat block/unblock, reports + snapshots | participant; reported pair and sender checked | `StoreUserReportRequest::after()` checks pair, conversation, sender; dedupe under lock | PASS |
| Calls `/calls/{call}/*` | participant; callee-only accept/reject; caller-only cancel | `assertParticipant` (404); role checks; reason whitelist; RTC only when joinable | PASS (SEC-M-01 business abuse open) |
| Gifts and gift requests | caller sends/accepts; callee requests/cancels | per-role checks under `lockAndSettle`; reserve and daily caps; MySQL races pass | PASS |
| Ratings | caller once, answered call | `assertMayRate`, unique row | PASS |
| Push decline (signed URL) | signed, callee only | `signed:relative`, expires at ring deadline | PASS |
| Push devices | own token | bound to current token, max 5 | PASS (SEC-M-03 accepted risk) |
| Notifications | owner only | `abort_unless` owner; scoped list | PASS |
| Stories incl. approval | approved visible to others | `mayView`; sandbox CSP on media | PASS |
| Spotlight | boys buy, girls 403 | `assertMayBook`; MySQL races pass | PASS |
| Profile/home/presence | eligible counterpart, not blocked | `isEligibleCounterpart` + blocks; explicit field lists | PASS |
| Host plans/earnings/withdrawals | paid girl only; eligibility under lock | 403 non-girls; `HostPlanEligibility::assertEligible` | PASS |
| Wallet/welcome plan/Razorpay | own orders; server prices; signature | `ownedPurchase`; prohibited client amount; webhook HMAC | PASS |
| OTP (app, website, mobile) | per-phone/IP caps, attempts, expiry, no enumeration | caps 3/10min phone+IP, 10/IP, daily caps, 5 tries, 5-min expiry, HMAC codes, neutral responses | PASS |
| Inactive/suspended/deleted members | blocked | `member.active` on every authenticated route | PASS |
| Webhooks (Razorpay, Agora, APITxT) | signature/secret | HMAC / token `hash_equals`, rate limits | PASS |
| Broadcast channels | own user channel; role channel; admin channels by permission | `routes/channels.php` checks; client events `none` | PASS |
| Admin panel (154 routes) | admin guard, session fingerprint, MFA; permission per route; step-up on finance/destructive | all present; SEC-A-01/02/04 fixed this round | PASS after fixes |

## Generated route table

Generated from `php artisan route:list --json` (backend `17c9502` + this round's uncommitted fixes). Auth: sanctum = member token, admin = admin guard, NONE = public.

| Area | Routes | Public or guest | No throttle middleware |
|---|---:|---:|---:|
| api | 257 | 22 | 8 |
| admin | 154 | 6 | 110 |
| other | 3 | 3 | 3 |

### Member API

| Method | URI | Auth | Admin permission | Throttle | MFA step-up | Action |
|---|---|---|---|---|---|---|
| GET|POST | `api/broadcasting/auth` | sanctum |  |  |  | `Illuminate\Broadcasting\BroadcastController@authenticate` |
| POST | `api/mobile/v1/account/deletion` | sanctum |  | api, 5,60,account-deletion |  | `Api\AccountController@requestDeletion` |
| POST | `api/mobile/v1/auth/logout` | sanctum |  |  |  | `Api\CustomerAuthController@logout` |
| GET | `api/mobile/v1/auth/me` | sanctum |  |  |  | `Api\CustomerAuthController@current` |
| POST | `api/mobile/v1/auth/otp/request` | NONE |  | customer-otp-request |  | `Api\App\Auth\AppAuthController@requestOtp` |
| POST | `api/mobile/v1/auth/otp/verify` | NONE |  | customer-otp-verify |  | `Api\App\Auth\AppAuthController@verifyOtp` |
| POST | `api/mobile/v1/auth/phone/link/request` | NONE |  | customer-otp-request |  | `Api\App\Auth\AppAuthController@requestPhoneLinkOtp` |
| POST | `api/mobile/v1/auth/phone/link/verify` | NONE |  | customer-otp-verify |  | `Api\App\Auth\AppAuthController@verifyPhoneLinkOtp` |
| POST | `api/mobile/v1/auth/register` | NONE |  | customer-register |  | `Api\App\Auth\AppAuthController@register` |
| GET | `api/mobile/v1/calls` | sanctum |  | api |  | `Api\CallController@index` |
| POST | `api/mobile/v1/calls` | sanctum |  | api, 10,1,calls-create |  | `Api\CallController@store` |
| GET | `api/mobile/v1/calls/config` | sanctum |  | api |  | `Api\CallController@config` |
| GET | `api/mobile/v1/calls/gift-catalog` | sanctum |  | api |  | `Api\CallGiftController@catalog` |
| GET | `api/mobile/v1/calls/incoming` | sanctum |  | api, 60,1,calls-incoming |  | `Api\CallController@incoming` |
| GET | `api/mobile/v1/calls/{call}` | sanctum |  | api |  | `Api\CallController@show` |
| DELETE | `api/mobile/v1/calls/{call}` | sanctum |  | api, 20,1,calls-hide |  | `Api\CallController@hide` |
| POST | `api/mobile/v1/calls/{call}/accept` | sanctum |  | api, 20,1,calls-action |  | `Api\CallController@accept` |
| POST | `api/mobile/v1/calls/{call}/cancel` | sanctum |  | api, 20,1,calls-action |  | `Api\CallController@cancel` |
| POST | `api/mobile/v1/calls/{call}/end` | sanctum |  | api, 20,1,calls-action |  | `Api\CallController@end` |
| POST | `api/mobile/v1/calls/{call}/gift-requests` | sanctum |  | api, 10,1,calls-gift-request |  | `Api\CallGiftController@storeRequest` |
| POST | `api/mobile/v1/calls/{call}/gift-requests/{giftRequest}/accept` | sanctum |  | api, 20,1,calls-gift |  | `Api\CallGiftController@accept` |
| POST | `api/mobile/v1/calls/{call}/gift-requests/{giftRequest}/cancel` | sanctum |  | api, 20,1,calls-action |  | `Api\CallGiftController@cancel` |
| POST | `api/mobile/v1/calls/{call}/gift-requests/{giftRequest}/decline` | sanctum |  | api, 20,1,calls-action |  | `Api\CallGiftController@decline` |
| POST | `api/mobile/v1/calls/{call}/gifts` | sanctum |  | api, 20,1,calls-gift |  | `Api\CallGiftController@store` |
| POST | `api/mobile/v1/calls/{call}/heartbeat` | sanctum |  | api, 30,1,calls-heartbeat |  | `Api\CallController@heartbeat` |
| POST | `api/mobile/v1/calls/{call}/rating` | sanctum |  | api, 20,1,calls-rating |  | `Api\CallRatingController@store` |
| POST | `api/mobile/v1/calls/{call}/rating/skip` | sanctum |  | api, 20,1,calls-rating |  | `Api\CallRatingController@skip` |
| POST | `api/mobile/v1/calls/{call}/reject` | sanctum |  | api, 20,1,calls-action |  | `Api\CallController@reject` |
| POST | `api/mobile/v1/calls/{call}/token` | sanctum |  | api, 20,1,calls-action |  | `Api\CallController@token` |
| GET | `api/mobile/v1/chat/conversations` | sanctum |  | chat-read |  | `Api\ChatController@index` |
| POST | `api/mobile/v1/chat/conversations` | sanctum |  | api, 12,1,chat-open |  | `Api\ChatController@open` |
| GET | `api/mobile/v1/chat/conversations/{conversation}` | sanctum |  | chat-read |  | `Api\ChatController@show` |
| POST | `api/mobile/v1/chat/conversations/{conversation}/block` | sanctum |  | api, 30,1,chat-block |  | `Api\ChatController@block` |
| DELETE | `api/mobile/v1/chat/conversations/{conversation}/block` | sanctum |  | api, 30,1,chat-block |  | `Api\ChatController@unblock` |
| POST | `api/mobile/v1/chat/conversations/{conversation}/extensions` | sanctum |  | api, 6,1,chat-extension |  | `Api\ChatController@purchaseExtension` |
| GET | `api/mobile/v1/chat/conversations/{conversation}/messages` | sanctum |  | chat-read |  | `Api\ChatController@messages` |
| POST | `api/mobile/v1/chat/conversations/{conversation}/messages` | sanctum |  | api, 30,1,chat-send |  | `Api\ChatController@send` |
| PATCH | `api/mobile/v1/chat/conversations/{conversation}/read` | sanctum |  | api |  | `Api\ChatController@read` |
| GET | `api/mobile/v1/chat/unread-count` | sanctum |  | chat-read |  | `Api\ChatController@unreadCount` |
| POST | `api/mobile/v1/devices` | sanctum |  | push-devices |  | `Api\App\PushDeviceController@store` |
| GET | `api/mobile/v1/documents/{document}` | NONE |  | 60,1 |  | `Api\DocumentController` |
| GET | `api/mobile/v1/home` | sanctum |  | api |  | `Api\Website\Home\HomeController@show` |
| GET | `api/mobile/v1/home/active-girls` | sanctum |  | api |  | `Api\Website\Home\HomeController@activeProfiles` |
| PUT | `api/mobile/v1/home/active-girls/{profileKey}/like` | sanctum |  | api |  | `Api\Website\Home\HomeController@activeProfileLike` |
| GET | `api/mobile/v1/home/active-girls/{profileKey}/photo` | sanctum |  | member-media |  | `Api\Website\Home\HomeController@activeProfilePhoto` |
| GET | `api/mobile/v1/home/active-profiles` | sanctum |  | api |  | `Api\Website\Home\HomeController@activeProfiles` |
| PUT | `api/mobile/v1/home/active-profiles/{profileKey}/interest` | sanctum |  | api |  | `Api\Website\Home\HomeController@activeProfileInterest` |
| PUT | `api/mobile/v1/home/active-profiles/{profileKey}/like` | sanctum |  | api |  | `Api\Website\Home\HomeController@activeProfileLike` |
| GET | `api/mobile/v1/home/active-profiles/{profileKey}/photo` | sanctum |  | member-media |  | `Api\Website\Home\HomeController@activeProfilePhoto` |
| PATCH | `api/mobile/v1/home/communication` | sanctum |  | api, 20,1,communication |  | `Api\Website\Home\HomeController@updateCommunication` |
| GET | `api/mobile/v1/home/explore` | sanctum |  | api |  | `Api\Website\Home\HomeController@explore` |
| GET | `api/mobile/v1/home/favorites` | sanctum |  | api |  | `Api\Website\Home\HomeController@favorites` |
| PUT | `api/mobile/v1/home/interactions/{target}` | sanctum |  | api |  | `Api\Website\Home\HomeController@interaction` |
| GET | `api/mobile/v1/home/likes-received` | sanctum |  | api |  | `Api\Website\Home\HomeController@likesReceived` |
| POST | `api/mobile/v1/home/posts` | sanctum |  | api |  | `Api\Website\Home\HomeController@createPost` |
| PATCH | `api/mobile/v1/home/presence` | sanctum |  | api, 20,1,presence |  | `Api\Website\Home\HomeController@presence` |
| PATCH | `api/mobile/v1/home/profile` | sanctum |  | api |  | `Api\Website\Home\HomeController@updateProfile` |
| POST | `api/mobile/v1/home/profile/photo` | sanctum |  | api, 6,1,profile-photo |  | `Api\Website\ProfileImageController@store` |
| GET | `api/mobile/v1/home/profile/photo/status` | sanctum |  | api |  | `Api\Website\ProfileImageController@status` |
| GET | `api/mobile/v1/home/profiles/{member}` | sanctum |  | api |  | `Api\Website\Home\HomeController@profile` |
| GET | `api/mobile/v1/home/profiles/{user}/photo` | sanctum |  | member-media |  | `Api\Website\Home\HomeController@profilePhoto` |
| GET | `api/mobile/v1/home/random-call-profiles` | sanctum |  | api |  | `Api\Website\Home\HomeController@randomCallProfiles` |
| GET | `api/mobile/v1/home/random-call-profiles/{profileKey}/photo` | sanctum |  | member-media |  | `Api\Website\Home\HomeController@randomCallProfilePhoto` |
| GET | `api/mobile/v1/home/stories` | sanctum |  | api, story-feed |  | `Api\Website\StoryController@index` |
| POST | `api/mobile/v1/home/stories` | sanctum |  | api, story-upload |  | `Api\Website\StoryController@store` |
| GET | `api/mobile/v1/home/stories/mine` | sanctum |  | api |  | `Api\Website\StoryController@mine` |
| GET | `api/mobile/v1/home/stories/settings` | sanctum |  | api |  | `Api\Website\StoryController@settings` |
| GET | `api/mobile/v1/home/stories/{story}` | sanctum |  | api |  | `Api\Website\StoryController@show` |
| DELETE | `api/mobile/v1/home/stories/{story}` | sanctum |  | api |  | `Api\Website\StoryController@destroy` |
| GET | `api/mobile/v1/home/stories/{story}/comments` | sanctum |  | api |  | `Api\Website\StoryController@comments` |
| POST | `api/mobile/v1/home/stories/{story}/comments` | sanctum |  | api, story-comment |  | `Api\Website\StoryController@storeComment` |
| DELETE | `api/mobile/v1/home/stories/{story}/comments/{comment}` | sanctum |  | api |  | `Api\Website\StoryController@destroyComment` |
| GET | `api/mobile/v1/home/stories/{story}/comments/{comment}/replies` | sanctum |  | api |  | `Api\Website\StoryController@replies` |
| POST | `api/mobile/v1/home/stories/{story}/comments/{comment}/replies` | sanctum |  | api, story-comment |  | `Api\Website\StoryController@storeReply` |
| GET | `api/mobile/v1/home/stories/{story}/media` | sanctum |  | member-media |  | `Api\Website\StoryController@media` |
| PUT | `api/mobile/v1/home/stories/{story}/reaction` | sanctum |  | api, story-reaction |  | `Api\Website\StoryController@reaction` |
| POST | `api/mobile/v1/home/stories/{story}/reports` | sanctum |  | api, story-report |  | `Api\Website\StoryController@report` |
| POST | `api/mobile/v1/home/stories/{story}/view` | sanctum |  | api, story-view |  | `Api\Website\StoryController@viewed` |
| POST | `api/mobile/v1/host-terms/acceptance` | sanctum |  | 10,1,host-terms-accept |  | `Api\HostTermsController@accept` |
| GET | `api/mobile/v1/host/earnings/chart` | sanctum |  | api |  | `Api\HostEarningsController@chart` |
| GET | `api/mobile/v1/host/earnings/overview` | sanctum |  | api |  | `Api\HostEarningsController@overview` |
| GET | `api/mobile/v1/host/earnings/statistics` | sanctum |  | api |  | `Api\HostEarningsController@statistics` |
| GET | `api/mobile/v1/host/earnings/transactions` | sanctum |  | api |  | `Api\HostEarningsController@transactions` |
| GET | `api/mobile/v1/host/payout-account` | sanctum |  | api |  | `Api\HostEarningsController@payoutAccount` |
| POST | `api/mobile/v1/host/payout-account` | sanctum |  | api, 6,1,host-payout-account |  | `Api\HostEarningsController@savePayoutAccount` |
| GET | `api/mobile/v1/host/plans` | sanctum |  | api |  | `Api\HostCallPlanController@index` |
| GET | `api/mobile/v1/host/plans/current` | sanctum |  | api |  | `Api\HostCallPlanController@current` |
| PUT | `api/mobile/v1/host/plans/selection` | sanctum |  | api, 6,1,host-plan-select |  | `Api\HostCallPlanController@select` |
| GET | `api/mobile/v1/host/ratings` | sanctum |  | api |  | `Api\CallRatingController@hostIndex` |
| POST | `api/mobile/v1/host/withdrawals` | sanctum |  | api, 6,1,host-withdrawal |  | `Api\HostEarningsController@createWithdrawal` |
| GET | `api/mobile/v1/host/withdrawals` | sanctum |  | api |  | `Api\HostEarningsController@withdrawals` |
| GET | `api/mobile/v1/host/withdrawals/eligibility` | sanctum |  | api |  | `Api\HostEarningsController@eligibility` |
| GET | `api/mobile/v1/notification-preferences` | sanctum |  | api |  | `Api\UserNotificationController@showPreferences` |
| PATCH | `api/mobile/v1/notification-preferences` | sanctum |  | api |  | `Api\UserNotificationController@preferences` |
| GET | `api/mobile/v1/notifications` | sanctum |  | api |  | `Api\UserNotificationController@index` |
| PATCH | `api/mobile/v1/notifications/read-all` | sanctum |  | api |  | `Api\UserNotificationController@readAll` |
| POST | `api/mobile/v1/notifications/{notification}/engagement` | sanctum |  | 120,1,notification-engagement |  | `Api\UserNotificationController@engagement` |
| PATCH | `api/mobile/v1/notifications/{notification}/read` | sanctum |  | api |  | `Api\UserNotificationController@read` |
| POST | `api/mobile/v1/push/calls/{call}/decline/{user}` | signed-url |  | push-decline |  | `Api\App\CallPushDeclineController` |
| GET | `api/mobile/v1/safety/blocked` | sanctum |  | api |  | `Api\SafetyController@blocked` |
| POST | `api/mobile/v1/safety/blocked` | sanctum |  | api, 30,1,safety-block |  | `Api\Website\Home\HomeController@blockMember` |
| DELETE | `api/mobile/v1/safety/blocked/{user}` | sanctum |  | api |  | `Api\SafetyController@unblock` |
| POST | `api/mobile/v1/safety/reports` | sanctum |  | api, 10,60,safety-reports |  | `Api\SafetyController@report` |
| GET | `api/mobile/v1/spotlight` | sanctum |  | api |  | `Api\Website\SpotlightController@settings` |
| GET | `api/mobile/v1/spotlight/availability` | sanctum |  | api |  | `Api\Website\SpotlightController@availability` |
| POST | `api/mobile/v1/spotlight/bookings` | sanctum |  | api, 6,1,spotlight-booking |  | `Api\Website\SpotlightController@store` |
| GET | `api/mobile/v1/spotlight/bookings` | sanctum |  | api |  | `Api\Website\SpotlightController@index` |
| GET | `api/mobile/v1/spotlight/bookings/{booking}/photo` | sanctum |  | member-media |  | `Api\Website\SpotlightController@photo` |
| GET | `api/mobile/v1/spotlight/current` | sanctum |  | api |  | `Api\Website\SpotlightController@current` |
| POST | `api/mobile/v1/spotlight/quote` | sanctum |  | api, 30,1,spotlight-quote |  | `Api\Website\SpotlightController@quote` |
| GET | `api/mobile/v1/support/requests` | sanctum |  | api |  | `Api\SupportChatController@index` |
| POST | `api/mobile/v1/support/requests` | sanctum |  | api, 5,1,support-request |  | `Api\SupportChatController@store` |
| GET | `api/mobile/v1/support/requests/{supportRequest}` | sanctum |  | api |  | `Api\SupportChatController@show` |
| POST | `api/mobile/v1/support/requests/{supportRequest}/messages` | sanctum |  | api, 10,1,support-send |  | `Api\SupportChatController@send` |
| PATCH | `api/mobile/v1/support/requests/{supportRequest}/read` | sanctum |  | api |  | `Api\SupportChatController@read` |
| GET | `api/mobile/v1/wallet` | sanctum |  | api |  | `Api\WalletController@show` |
| POST | `api/mobile/v1/wallet/demo-purchases` | sanctum |  | api, wallet-order |  | `Api\WalletController@createDemoPurchase` |
| GET | `api/mobile/v1/wallet/orders` | sanctum |  | api |  | `Api\WalletController@orders` |
| POST | `api/mobile/v1/wallet/orders` | sanctum |  | api, wallet-order |  | `Api\WalletController@createOrder` |
| GET | `api/mobile/v1/wallet/orders/{order}` | sanctum |  | api |  | `Api\WalletController@showOrder` |
| POST | `api/mobile/v1/wallet/orders/{order}/failure` | sanctum |  | api, wallet-failure |  | `Api\WalletController@recordFailure` |
| POST | `api/mobile/v1/wallet/orders/{order}/verify` | sanctum |  | api, wallet-verify |  | `Api\WalletController@verifyOrder` |
| GET | `api/mobile/v1/wallet/packages` | sanctum |  | api |  | `Api\WalletController@packages` |
| GET | `api/mobile/v1/wallet/transactions` | sanctum |  | api |  | `Api\WalletController@transactions` |
| POST | `api/v1/account/deletion` | sanctum |  | api, 5,60,account-deletion |  | `Api\AccountController@requestDeletion` |
| POST | `api/v1/agora/notifications` | NONE |  |  |  | `Api\AgoraNotificationController` |
| POST | `api/v1/app/auth/logout` | sanctum |  |  |  | `Api\CustomerAuthController@logout` |
| GET | `api/v1/app/auth/me` | sanctum |  |  |  | `Api\CustomerAuthController@current` |
| POST | `api/v1/app/auth/otp/request` | NONE |  | customer-otp-request |  | `Api\App\Auth\AppAuthController@requestOtp` |
| POST | `api/v1/app/auth/otp/verify` | NONE |  | customer-otp-verify |  | `Api\App\Auth\AppAuthController@verifyOtp` |
| POST | `api/v1/app/auth/phone/link/request` | NONE |  | customer-otp-request |  | `Api\App\Auth\AppAuthController@requestPhoneLinkOtp` |
| POST | `api/v1/app/auth/phone/link/verify` | NONE |  | customer-otp-verify |  | `Api\App\Auth\AppAuthController@verifyPhoneLinkOtp` |
| POST | `api/v1/app/auth/register` | NONE |  | customer-register |  | `Api\App\Auth\AppAuthController@register` |
| POST | `api/v1/auth/login` | NONE |  | customer-auth |  | `Api\CustomerAuthController@login` |
| POST | `api/v1/auth/logout` | sanctum |  |  |  | `Api\CustomerAuthController@logout` |
| GET | `api/v1/auth/me` | sanctum |  |  |  | `Api\CustomerAuthController@current` |
| POST | `api/v1/auth/register` | NONE |  | customer-auth |  | `Api\CustomerAuthController@register` |
| GET | `api/v1/calls` | sanctum |  | api |  | `Api\CallController@index` |
| POST | `api/v1/calls` | sanctum |  | api, 10,1,calls-create |  | `Api\CallController@store` |
| GET | `api/v1/calls/config` | sanctum |  | api |  | `Api\CallController@config` |
| GET | `api/v1/calls/gift-catalog` | sanctum |  | api |  | `Api\CallGiftController@catalog` |
| GET | `api/v1/calls/incoming` | sanctum |  | api, 60,1,calls-incoming |  | `Api\CallController@incoming` |
| GET | `api/v1/calls/{call}` | sanctum |  | api |  | `Api\CallController@show` |
| DELETE | `api/v1/calls/{call}` | sanctum |  | api, 20,1,calls-hide |  | `Api\CallController@hide` |
| POST | `api/v1/calls/{call}/accept` | sanctum |  | api, 20,1,calls-action |  | `Api\CallController@accept` |
| POST | `api/v1/calls/{call}/cancel` | sanctum |  | api, 20,1,calls-action |  | `Api\CallController@cancel` |
| POST | `api/v1/calls/{call}/end` | sanctum |  | api, 20,1,calls-action |  | `Api\CallController@end` |
| POST | `api/v1/calls/{call}/gift-requests` | sanctum |  | api, 10,1,calls-gift-request |  | `Api\CallGiftController@storeRequest` |
| POST | `api/v1/calls/{call}/gift-requests/{giftRequest}/accept` | sanctum |  | api, 20,1,calls-gift |  | `Api\CallGiftController@accept` |
| POST | `api/v1/calls/{call}/gift-requests/{giftRequest}/cancel` | sanctum |  | api, 20,1,calls-action |  | `Api\CallGiftController@cancel` |
| POST | `api/v1/calls/{call}/gift-requests/{giftRequest}/decline` | sanctum |  | api, 20,1,calls-action |  | `Api\CallGiftController@decline` |
| POST | `api/v1/calls/{call}/gifts` | sanctum |  | api, 20,1,calls-gift |  | `Api\CallGiftController@store` |
| POST | `api/v1/calls/{call}/heartbeat` | sanctum |  | api, 30,1,calls-heartbeat |  | `Api\CallController@heartbeat` |
| POST | `api/v1/calls/{call}/rating` | sanctum |  | api, 20,1,calls-rating |  | `Api\CallRatingController@store` |
| POST | `api/v1/calls/{call}/rating/skip` | sanctum |  | api, 20,1,calls-rating |  | `Api\CallRatingController@skip` |
| POST | `api/v1/calls/{call}/reject` | sanctum |  | api, 20,1,calls-action |  | `Api\CallController@reject` |
| POST | `api/v1/calls/{call}/token` | sanctum |  | api, 20,1,calls-action |  | `Api\CallController@token` |
| GET | `api/v1/chat/conversations` | sanctum |  | chat-read |  | `Api\ChatController@index` |
| POST | `api/v1/chat/conversations` | sanctum |  | api, 12,1,chat-open |  | `Api\ChatController@open` |
| GET | `api/v1/chat/conversations/{conversation}` | sanctum |  | chat-read |  | `Api\ChatController@show` |
| POST | `api/v1/chat/conversations/{conversation}/block` | sanctum |  | api, 30,1,chat-block |  | `Api\ChatController@block` |
| DELETE | `api/v1/chat/conversations/{conversation}/block` | sanctum |  | api, 30,1,chat-block |  | `Api\ChatController@unblock` |
| POST | `api/v1/chat/conversations/{conversation}/extensions` | sanctum |  | api, 6,1,chat-extension |  | `Api\ChatController@purchaseExtension` |
| GET | `api/v1/chat/conversations/{conversation}/messages` | sanctum |  | chat-read |  | `Api\ChatController@messages` |
| POST | `api/v1/chat/conversations/{conversation}/messages` | sanctum |  | api, 30,1,chat-send |  | `Api\ChatController@send` |
| PATCH | `api/v1/chat/conversations/{conversation}/read` | sanctum |  | api |  | `Api\ChatController@read` |
| GET | `api/v1/chat/unread-count` | sanctum |  | chat-read |  | `Api\ChatController@unreadCount` |
| GET | `api/v1/documents/{document}` | NONE |  | 60,1 |  | `Api\DocumentController` |
| GET | `api/v1/home` | sanctum |  | api |  | `Api\Website\Home\HomeController@show` |
| GET | `api/v1/home/active-girls` | sanctum |  | api |  | `Api\Website\Home\HomeController@activeProfiles` |
| PUT | `api/v1/home/active-girls/{profileKey}/like` | sanctum |  | api |  | `Api\Website\Home\HomeController@activeProfileLike` |
| GET | `api/v1/home/active-girls/{profileKey}/photo` | sanctum |  | member-media |  | `Api\Website\Home\HomeController@activeProfilePhoto` |
| GET | `api/v1/home/active-profiles` | sanctum |  | api |  | `Api\Website\Home\HomeController@activeProfiles` |
| PUT | `api/v1/home/active-profiles/{profileKey}/interest` | sanctum |  | api |  | `Api\Website\Home\HomeController@activeProfileInterest` |
| PUT | `api/v1/home/active-profiles/{profileKey}/like` | sanctum |  | api |  | `Api\Website\Home\HomeController@activeProfileLike` |
| GET | `api/v1/home/active-profiles/{profileKey}/photo` | sanctum |  | member-media |  | `Api\Website\Home\HomeController@activeProfilePhoto` |
| PATCH | `api/v1/home/communication` | sanctum |  | api, 20,1,communication |  | `Api\Website\Home\HomeController@updateCommunication` |
| GET | `api/v1/home/explore` | sanctum |  | api |  | `Api\Website\Home\HomeController@explore` |
| GET | `api/v1/home/favorites` | sanctum |  | api |  | `Api\Website\Home\HomeController@favorites` |
| PUT | `api/v1/home/interactions/{target}` | sanctum |  | api |  | `Api\Website\Home\HomeController@interaction` |
| GET | `api/v1/home/likes-received` | sanctum |  | api |  | `Api\Website\Home\HomeController@likesReceived` |
| POST | `api/v1/home/posts` | sanctum |  | api |  | `Api\Website\Home\HomeController@createPost` |
| PATCH | `api/v1/home/presence` | sanctum |  | api, 20,1,presence |  | `Api\Website\Home\HomeController@presence` |
| PATCH | `api/v1/home/profile` | sanctum |  | api |  | `Api\Website\Home\HomeController@updateProfile` |
| POST | `api/v1/home/profile/photo` | sanctum |  | api, 6,1,profile-photo |  | `Api\Website\ProfileImageController@store` |
| GET | `api/v1/home/profile/photo/status` | sanctum |  | api |  | `Api\Website\ProfileImageController@status` |
| GET | `api/v1/home/profiles/{member}` | sanctum |  | api |  | `Api\Website\Home\HomeController@profile` |
| GET | `api/v1/home/profiles/{user}/photo` | sanctum |  | member-media |  | `Api\Website\Home\HomeController@profilePhoto` |
| GET | `api/v1/home/random-call-profiles` | sanctum |  | api |  | `Api\Website\Home\HomeController@randomCallProfiles` |
| GET | `api/v1/home/random-call-profiles/{profileKey}/photo` | sanctum |  | member-media |  | `Api\Website\Home\HomeController@randomCallProfilePhoto` |
| GET | `api/v1/home/stories` | sanctum |  | api, story-feed |  | `Api\Website\StoryController@index` |
| POST | `api/v1/home/stories` | sanctum |  | api, story-upload |  | `Api\Website\StoryController@store` |
| GET | `api/v1/home/stories/mine` | sanctum |  | api |  | `Api\Website\StoryController@mine` |
| GET | `api/v1/home/stories/settings` | sanctum |  | api |  | `Api\Website\StoryController@settings` |
| GET | `api/v1/home/stories/{story}` | sanctum |  | api |  | `Api\Website\StoryController@show` |
| DELETE | `api/v1/home/stories/{story}` | sanctum |  | api |  | `Api\Website\StoryController@destroy` |
| GET | `api/v1/home/stories/{story}/comments` | sanctum |  | api |  | `Api\Website\StoryController@comments` |
| POST | `api/v1/home/stories/{story}/comments` | sanctum |  | api, story-comment |  | `Api\Website\StoryController@storeComment` |
| DELETE | `api/v1/home/stories/{story}/comments/{comment}` | sanctum |  | api |  | `Api\Website\StoryController@destroyComment` |
| GET | `api/v1/home/stories/{story}/comments/{comment}/replies` | sanctum |  | api |  | `Api\Website\StoryController@replies` |
| POST | `api/v1/home/stories/{story}/comments/{comment}/replies` | sanctum |  | api, story-comment |  | `Api\Website\StoryController@storeReply` |
| GET | `api/v1/home/stories/{story}/media` | sanctum |  | member-media |  | `Api\Website\StoryController@media` |
| PUT | `api/v1/home/stories/{story}/reaction` | sanctum |  | api, story-reaction |  | `Api\Website\StoryController@reaction` |
| POST | `api/v1/home/stories/{story}/reports` | sanctum |  | api, story-report |  | `Api\Website\StoryController@report` |
| POST | `api/v1/home/stories/{story}/view` | sanctum |  | api, story-view |  | `Api\Website\StoryController@viewed` |
| POST | `api/v1/host-terms/acceptance` | sanctum |  | 10,1,host-terms-accept |  | `Api\HostTermsController@accept` |
| GET | `api/v1/host/earnings/chart` | sanctum |  | api |  | `Api\HostEarningsController@chart` |
| GET | `api/v1/host/earnings/overview` | sanctum |  | api |  | `Api\HostEarningsController@overview` |
| GET | `api/v1/host/earnings/statistics` | sanctum |  | api |  | `Api\HostEarningsController@statistics` |
| GET | `api/v1/host/earnings/transactions` | sanctum |  | api |  | `Api\HostEarningsController@transactions` |
| GET | `api/v1/host/payout-account` | sanctum |  | api |  | `Api\HostEarningsController@payoutAccount` |
| POST | `api/v1/host/payout-account` | sanctum |  | api, 6,1,host-payout-account |  | `Api\HostEarningsController@savePayoutAccount` |
| GET | `api/v1/host/plans` | sanctum |  | api |  | `Api\HostCallPlanController@index` |
| GET | `api/v1/host/plans/current` | sanctum |  | api |  | `Api\HostCallPlanController@current` |
| PUT | `api/v1/host/plans/selection` | sanctum |  | api, 6,1,host-plan-select |  | `Api\HostCallPlanController@select` |
| GET | `api/v1/host/ratings` | sanctum |  | api |  | `Api\CallRatingController@hostIndex` |
| POST | `api/v1/host/withdrawals` | sanctum |  | api, 6,1,host-withdrawal |  | `Api\HostEarningsController@createWithdrawal` |
| GET | `api/v1/host/withdrawals` | sanctum |  | api |  | `Api\HostEarningsController@withdrawals` |
| GET | `api/v1/host/withdrawals/eligibility` | sanctum |  | api |  | `Api\HostEarningsController@eligibility` |
| GET | `api/v1/notification-preferences` | sanctum |  | api |  | `Api\UserNotificationController@showPreferences` |
| PATCH | `api/v1/notification-preferences` | sanctum |  | api |  | `Api\UserNotificationController@preferences` |
| GET | `api/v1/notifications` | sanctum |  | api |  | `Api\UserNotificationController@index` |
| PATCH | `api/v1/notifications/read-all` | sanctum |  | api |  | `Api\UserNotificationController@readAll` |
| POST | `api/v1/notifications/{notification}/engagement` | sanctum |  | 120,1,notification-engagement |  | `Api\UserNotificationController@engagement` |
| PATCH | `api/v1/notifications/{notification}/read` | sanctum |  | api |  | `Api\UserNotificationController@read` |
| POST | `api/v1/payments/razorpay/webhook` | NONE |  | 600,1,razorpay-webhook |  | `Api\RazorpayWebhookController` |
| GET | `api/v1/safety/blocked` | sanctum |  | api |  | `Api\SafetyController@blocked` |
| POST | `api/v1/safety/blocked` | sanctum |  | api, 30,1,safety-block |  | `Api\Website\Home\HomeController@blockMember` |
| DELETE | `api/v1/safety/blocked/{user}` | sanctum |  | api |  | `Api\SafetyController@unblock` |
| POST | `api/v1/safety/reports` | sanctum |  | api, 10,60,safety-reports |  | `Api\SafetyController@report` |
| POST | `api/v1/sms/apitxt/delivery-reports/{token}` | NONE |  | 600,1,apitxt-webhook |  | `Api\ApiTxtDeliveryWebhookController` |
| GET | `api/v1/spotlight` | sanctum |  | api |  | `Api\Website\SpotlightController@settings` |
| GET | `api/v1/spotlight/availability` | sanctum |  | api |  | `Api\Website\SpotlightController@availability` |
| POST | `api/v1/spotlight/bookings` | sanctum |  | api, 6,1,spotlight-booking |  | `Api\Website\SpotlightController@store` |
| GET | `api/v1/spotlight/bookings` | sanctum |  | api |  | `Api\Website\SpotlightController@index` |
| GET | `api/v1/spotlight/bookings/{booking}/photo` | sanctum |  | member-media |  | `Api\Website\SpotlightController@photo` |
| GET | `api/v1/spotlight/current` | sanctum |  | api |  | `Api\Website\SpotlightController@current` |
| POST | `api/v1/spotlight/quote` | sanctum |  | api, 30,1,spotlight-quote |  | `Api\Website\SpotlightController@quote` |
| GET | `api/v1/support/requests` | sanctum |  | api |  | `Api\SupportChatController@index` |
| POST | `api/v1/support/requests` | sanctum |  | api, 5,1,support-request |  | `Api\SupportChatController@store` |
| GET | `api/v1/support/requests/{supportRequest}` | sanctum |  | api |  | `Api\SupportChatController@show` |
| POST | `api/v1/support/requests/{supportRequest}/messages` | sanctum |  | api, 10,1,support-send |  | `Api\SupportChatController@send` |
| PATCH | `api/v1/support/requests/{supportRequest}/read` | sanctum |  | api |  | `Api\SupportChatController@read` |
| GET | `api/v1/wallet` | sanctum |  | api |  | `Api\WalletController@show` |
| POST | `api/v1/wallet/demo-purchases` | sanctum |  | api, wallet-order |  | `Api\WalletController@createDemoPurchase` |
| GET | `api/v1/wallet/orders` | sanctum |  | api |  | `Api\WalletController@orders` |
| POST | `api/v1/wallet/orders` | sanctum |  | api, wallet-order |  | `Api\WalletController@createOrder` |
| GET | `api/v1/wallet/orders/{order}` | sanctum |  | api |  | `Api\WalletController@showOrder` |
| POST | `api/v1/wallet/orders/{order}/failure` | sanctum |  | api, wallet-failure |  | `Api\WalletController@recordFailure` |
| POST | `api/v1/wallet/orders/{order}/verify` | sanctum |  | api, wallet-verify |  | `Api\WalletController@verifyOrder` |
| GET | `api/v1/wallet/packages` | sanctum |  | api |  | `Api\WalletController@packages` |
| GET | `api/v1/wallet/transactions` | sanctum |  | api |  | `Api\WalletController@transactions` |
| POST | `api/v1/website/auth/otp/request` | NONE |  | customer-otp-request |  | `Api\Website\Auth\WebsiteOtpAuthController@requestOtp` |
| POST | `api/v1/website/auth/otp/verify` | NONE |  | customer-otp-verify |  | `Api\Website\Auth\WebsiteOtpAuthController@verifyOtp` |
| POST | `api/v1/website/auth/phone/link/request` | NONE |  | customer-otp-request |  | `Api\Website\Auth\WebsiteOtpAuthController@requestPhoneLinkOtp` |
| POST | `api/v1/website/auth/phone/link/verify` | NONE |  | customer-otp-verify |  | `Api\Website\Auth\WebsiteOtpAuthController@verifyPhoneLinkOtp` |
| POST | `api/v1/website/auth/register` | NONE |  | customer-register |  | `Api\Website\Auth\WebsiteOtpAuthController@register` |

### Admin panel

| Method | URI | Auth | Admin permission | Throttle | MFA step-up | Action |
|---|---|---|---|---|---|---|
| GET | `admin` | admin |  |  |  | `Closure` |
| GET | `admin/accounts-analytics` | admin | accounts_analytics.view |  |  | `Admin\AccountsAnalyticsController@index` |
| PATCH | `admin/accounts-analytics/alerts/{alert}/acknowledge` | admin | accounts_analytics.view, accounts_analytics.sync |  |  | `Admin\AccountsAnalyticsController@acknowledgeAlert` |
| POST | `admin/accounts-analytics/export` | admin | accounts_analytics.view, exports.create | 10,1 | yes | `Admin\AccountsAnalyticsController@export` |
| PUT | `admin/accounts-analytics/providers/{provider}/settings` | admin | accounts_analytics.view, accounts_analytics.manage | 20,1 | yes | `Admin\AccountsAnalyticsController@updateSettings` |
| POST | `admin/accounts-analytics/providers/{provider}/sync` | admin | accounts_analytics.view, accounts_analytics.sync | 10,1 |  | `Admin\AccountsAnalyticsController@sync` |
| GET | `admin/accounts-analytics/razorpay/transactions` | admin | accounts_analytics.view | 30,1 |  | `Admin\AccountsAnalyticsRazorpayTransactionsController` |
| GET | `admin/accounts-analytics/sync-status` | admin | accounts_analytics.view | 120,1 |  | `Admin\AccountsAnalyticsController@syncStatus` |
| GET | `admin/administrators` | admin | admins.manage |  |  | `Admin\AdminManagementController@index` |
| PATCH | `admin/administrators/roles/{role}/permissions` | admin | admins.manage |  | yes | `Admin\AdminManagementController@updateRolePermissions` |
| POST | `admin/administrators/{admin}/mfa-reset` | admin | admins.manage, admins.mfa.reset |  | yes | `Admin\AdminMfaController@reset` |
| PATCH | `admin/administrators/{admin}/role` | admin | admins.manage |  | yes | `Admin\AdminManagementController@assignRole` |
| GET | `admin/audit-logs` | admin | audit_logs.view |  |  | `Admin\AdminAuditController@index` |
| POST | `admin/broadcasting/auth` | admin |  | 60,1 |  | `Closure` |
| GET | `admin/calls` | admin | calls.view |  |  | `Admin\CallSessionController@index` |
| GET | `admin/calls/{call}` | admin | calls.view |  |  | `Admin\CallSessionController@show` |
| POST | `admin/calls/{call}/end` | admin | calls.view, calls.end | 20,1 | yes | `Admin\CallSessionController@end` |
| GET | `admin/chat-monitoring` | admin | conversations.view | 60,1,admin-chatmon-pages |  | `Admin\ChatMonitoringController@index` |
| GET | `admin/chat-monitoring/{conversation}` | admin | conversations.view | 60,1,admin-chatmon-pages |  | `Admin\ChatMonitoringController@show` |
| GET | `admin/chat-monitoring/{conversation}/messages` | admin | conversations.view, conversations.evidence.view | 120,1,admin-chatmon-messages | yes | `Admin\ChatMonitoringController@messages` |
| GET | `admin/chat-monitoring/{conversation}/messages/search` | admin | conversations.view, conversations.evidence.view | 30,1,admin-chatmon-search | yes | `Admin\ChatMonitoringController@search` |
| GET | `admin/coin-economy` | admin | coin_revenue.manage |  |  | `Admin\CoinRevenueController@index` |
| POST | `admin/coin-economy/expenses` | admin | coin_revenue.manage |  | yes | `Admin\CoinRevenueController@storeExpense` |
| PATCH | `admin/coin-economy/expenses/{expense}/status` | admin | coin_revenue.manage |  | yes | `Admin\CoinRevenueController@updateExpenseStatus` |
| POST | `admin/coin-economy/preview` | admin | coin_revenue.manage | 30,1 |  | `Admin\CoinRevenueController@preview` |
| PATCH | `admin/coin-economy/settings` | admin | coin_revenue.manage |  | yes | `Admin\CoinRevenueController@update` |
| GET | `admin/coin-packages` | admin | coin_packages.manage |  |  | `Admin\CoinPackageController@index` |
| POST | `admin/coin-packages` | admin | coin_packages.manage |  | yes | `Admin\CoinPackageController@store` |
| PATCH | `admin/coin-packages/order` | admin | coin_packages.manage |  | yes | `Admin\CoinPackageController@reorder` |
| GET | `admin/coin-packages/{package}` | admin | coin_packages.manage |  |  | `Admin\CoinPackageController@show` |
| PATCH | `admin/coin-packages/{package}` | admin | coin_packages.manage |  | yes | `Admin\CoinPackageController@update` |
| GET | `admin/contact-requests` | admin | support.manage |  |  | `Admin\ContactRequestController@index` |
| GET | `admin/contact-requests/{contactRequest}` | admin | support.manage |  |  | `Admin\ContactRequestController@show` |
| POST | `admin/contact-requests/{contactRequest}/messages` | admin | support.manage | 60,1 |  | `Admin\ContactRequestController@reply` |
| PATCH | `admin/contact-requests/{contactRequest}/status` | admin | support.manage |  |  | `Admin\ContactRequestController@updateStatus` |
| GET | `admin/dashboard` | admin | dashboard.view |  |  | `Admin\DashboardController` |
| GET | `admin/gift-catalog` | admin | gifts.view |  |  | `Admin\GiftCatalogController@index` |
| POST | `admin/gift-catalog` | admin | gifts.view, gifts.settings.manage | 30,1,admin-gift-catalog | yes | `Admin\GiftCatalogController@store` |
| PATCH | `admin/gift-catalog/order` | admin | gifts.view, gifts.settings.manage | 30,1,admin-gift-catalog | yes | `Admin\GiftCatalogController@reorder` |
| PATCH | `admin/gift-catalog/{gift}` | admin | gifts.view, gifts.settings.manage | 30,1,admin-gift-catalog | yes | `Admin\GiftCatalogController@update` |
| DELETE | `admin/gift-catalog/{gift}` | admin | gifts.view, gifts.settings.manage | 30,1,admin-gift-catalog | yes | `Admin\GiftCatalogController@destroy` |
| GET | `admin/gifts` | admin | gifts.view |  |  | `Admin\GiftController@index` |
| POST | `admin/gifts/export` | admin | gifts.view, exports.create | 10,1 | yes | `Admin\GiftController@export` |
| PATCH | `admin/gifts/settings` | admin | gifts.view, gifts.settings.manage | 10,1,admin-gift-settings | yes | `Admin\GiftController@updateSettings` |
| GET | `admin/host-plans` | admin | host_plans.manage |  |  | `Admin\HostCallPlanController@index` |
| POST | `admin/host-plans` | admin | host_plans.manage |  | yes | `Admin\HostCallPlanController@store` |
| PATCH | `admin/host-plans/settings` | admin | host_plans.manage |  | yes | `Admin\HostCallPlanController@updateSettings` |
| PATCH | `admin/host-plans/{plan}` | admin | host_plans.manage |  | yes | `Admin\HostCallPlanController@update` |
| DELETE | `admin/host-plans/{plan}` | admin | host_plans.manage |  | yes | `Admin\HostCallPlanController@destroy` |
| GET | `admin/hosts` | admin | users.view |  |  | `Admin\UserController@hosts` |
| GET | `admin/login` | NONE |  |  |  | `Admin\AdminAuthController@create` |
| POST | `admin/login` | NONE |  | admin-login |  | `Admin\AdminAuthController@store` |
| POST | `admin/logout` | admin |  |  |  | `Admin\AdminAuthController@destroy` |
| GET | `admin/mfa/challenge` | admin |  |  |  | `Admin\AdminMfaController@challenge` |
| POST | `admin/mfa/challenge` | admin |  | 30,1,admin-mfa |  | `Admin\AdminMfaController@verifyChallenge` |
| GET | `admin/mfa/confirm` | admin |  |  |  | `Admin\AdminMfaController@confirm` |
| POST | `admin/mfa/confirm` | admin |  | 30,1,admin-mfa |  | `Admin\AdminMfaController@verifyConfirm` |
| GET | `admin/mfa/recovery-codes` | admin |  |  |  | `Admin\AdminMfaController@recoveryCodes` |
| POST | `admin/mfa/recovery-codes` | admin |  |  |  | `Admin\AdminMfaController@acknowledgeRecoveryCodes` |
| GET | `admin/mfa/setup` | admin |  |  |  | `Admin\AdminMfaController@setup` |
| POST | `admin/mfa/setup` | admin |  | 30,1,admin-mfa |  | `Admin\AdminMfaController@confirmSetup` |
| GET | `admin/notification-campaigns` | admin | notifications.templates.manage |  |  | `Admin\NotificationCampaignController@index` |
| POST | `admin/notification-campaigns` | admin | notifications.templates.manage | 10,1 | yes | `Admin\NotificationCampaignController@store` |
| GET | `admin/notification-campaigns/preview` | admin | notifications.templates.manage |  |  | `Admin\NotificationCampaignController@preview` |
| GET | `admin/notification-campaigns/recipient-count` | admin | notifications.templates.manage |  |  | `Admin\NotificationCampaignController@count` |
| GET | `admin/notification-campaigns/recipients` | admin | notifications.templates.manage | 30,1 |  | `Admin\NotificationCampaignController@recipients` |
| GET | `admin/notification-campaigns/{campaign}` | admin | notifications.templates.manage |  |  | `Admin\NotificationCampaignController@show` |
| PATCH | `admin/notification-campaigns/{campaign}/cancel` | admin | notifications.templates.manage |  |  | `Admin\NotificationCampaignController@cancel` |
| POST | `admin/notification-images` | admin | notifications.templates.manage | 20,1 | yes | `Admin\NotificationTemplateController@uploadImage` |
| GET | `admin/notification-templates` | admin | notifications.templates.manage |  |  | `Admin\NotificationTemplateController@index` |
| POST | `admin/notification-templates` | admin | notifications.templates.manage |  | yes | `Admin\NotificationTemplateController@store` |
| PATCH | `admin/notification-templates/{template}` | admin | notifications.templates.manage |  | yes | `Admin\NotificationTemplateController@update` |
| DELETE | `admin/notification-templates/{template}` | admin | notifications.templates.manage |  | yes | `Admin\NotificationTemplateController@destroy` |
| POST | `admin/notification-templates/{template}/duplicate` | admin | notifications.templates.manage |  | yes | `Admin\NotificationTemplateController@duplicate` |
| PATCH | `admin/notification-templates/{template}/toggle` | admin | notifications.templates.manage |  | yes | `Admin\NotificationTemplateController@toggle` |
| GET | `admin/notifications/automatic` | admin | notifications.automatic.manage |  |  | `Admin\AutomaticNotificationController@index` |
| PATCH | `admin/notifications/automatic/settings` | admin | notifications.automatic.manage |  | yes | `Admin\AutomaticNotificationController@updateSettings` |
| PATCH | `admin/notifications/automatic/types/{key}` | admin | notifications.automatic.manage |  | yes | `Admin\AutomaticNotificationController@updateType` |
| GET | `admin/notifications/automatic/users` | admin | notifications.automatic.manage | 30,1 |  | `Admin\AutomaticNotificationController@searchUsers` |
| GET | `admin/notifications/automatic/users/{user}` | admin | notifications.automatic.manage |  |  | `Admin\AutomaticNotificationController@showUser` |
| PUT | `admin/notifications/automatic/users/{user}/overrides` | admin | notifications.automatic.manage |  | yes | `Admin\AutomaticNotificationController@setOverride` |
| DELETE | `admin/notifications/automatic/users/{user}/overrides` | admin | notifications.automatic.manage |  | yes | `Admin\AutomaticNotificationController@resetOverrides` |
| POST | `admin/password/email` | NONE |  | admin-login |  | `Admin\AdminPasswordResetController@sendLink` |
| GET | `admin/password/forgot` | NONE |  |  |  | `Admin\AdminPasswordResetController@requestLink` |
| POST | `admin/password/reset` | NONE |  | admin-login |  | `Admin\AdminPasswordResetController@reset` |
| GET | `admin/password/reset/{token}` | NONE |  |  |  | `Admin\AdminPasswordResetController@edit` |
| GET | `admin/payments` | admin | payments.view |  |  | `Admin\CoinPurchaseController@index` |
| POST | `admin/payments/export` | admin | payments.view, exports.create | 10,1 | yes | `Admin\CoinPurchaseController@export` |
| POST | `admin/payments/monitoring/alerts/{alert}/acknowledge` | admin | payments.view, payments.reconcile | 60,1 | yes | `Admin\PaymentReviewController@acknowledgeAlert` |
| POST | `admin/payments/monitoring/alerts/{alert}/resolve` | admin | payments.view, payments.reconcile | 60,1 | yes | `Admin\PaymentReviewController@resolveAlert` |
| POST | `admin/payments/monitoring/discrepancies/{discrepancy}/acknowledge` | admin | payments.view, payments.reconcile | 60,1 | yes | `Admin\PaymentReviewController@acknowledgeDiscrepancy` |
| POST | `admin/payments/monitoring/discrepancies/{discrepancy}/repair` | admin | payments.view, payments.reconcile | 60,1 | yes | `Admin\PaymentReviewController@repairDiscrepancy` |
| POST | `admin/payments/monitoring/discrepancies/{discrepancy}/resolve` | admin | payments.view, payments.reconcile | 60,1 | yes | `Admin\PaymentReviewController@resolveDiscrepancy` |
| POST | `admin/payments/monitoring/restrictions/{restriction}/lift` | admin | payments.view, payments.reconcile | 60,1 | yes | `Admin\PaymentReviewController@liftRestriction` |
| GET | `admin/payments/webhooks` | admin | payments.view |  |  | `Admin\PaymentWebhookController@index` |
| POST | `admin/payments/webhooks/{event}/replay` | admin | payments.view, payments.reconcile | 30,1 | yes | `Admin\PaymentWebhookController@replay` |
| GET | `admin/payments/{purchase}` | admin | payments.view |  |  | `Admin\CoinPurchaseController@show` |
| POST | `admin/payments/{purchase}/reconcile` | admin | payments.view, payments.reconcile | 20,1 | yes | `Admin\CoinPurchaseController@reconcile` |
| POST | `admin/payments/{purchase}/refunds` | admin | payments.view, payments.refund | 20,1 | yes | `Admin\CoinPurchaseController@refund` |
| GET | `admin/profile-image-reviews` | admin | users.profile.moderate |  |  | `Admin\ProfileImageReviewController@index` |
| PATCH | `admin/profile-image-reviews/{user}` | admin | users.profile.moderate |  |  | `Admin\ProfileImageReviewController@update` |
| GET | `admin/profile-image-reviews/{user}/media` | admin | users.profile.moderate |  |  | `Admin\ProfileImageReviewController@media` |
| GET | `admin/reports` | admin | reports.review |  |  | `Admin\UserReportController@index` |
| GET | `admin/reports/{report}` | admin | reports.review |  |  | `Admin\UserReportController@show` |
| PATCH | `admin/reports/{report}/status` | admin | reports.review |  |  | `Admin\UserReportController@updateStatus` |
| GET | `admin/security` | admin |  |  |  | `Admin\AdminMfaController@security` |
| POST | `admin/security/recovery-codes` | admin |  |  | yes | `Admin\AdminMfaController@regenerateRecoveryCodes` |
| GET | `admin/spotlight` | admin | spotlight.view |  |  | `Admin\SpotlightController@index` |
| GET | `admin/spotlight/bookings/{booking}` | admin | spotlight.view |  |  | `Admin\SpotlightController@show` |
| PATCH | `admin/spotlight/bookings/{booking}/cancel` | admin | spotlight.view, spotlight.cancel, spotlight.refund |  | yes | `Admin\SpotlightController@cancel` |
| POST | `admin/spotlight/calendar/blocks` | admin | spotlight.view, spotlight.calendar.manage |  |  | `Admin\SpotlightController@block` |
| DELETE | `admin/spotlight/calendar/blocks/{date}/{gender}` | admin | spotlight.view, spotlight.calendar.manage |  |  | `Admin\SpotlightController@unblock` |
| POST | `admin/spotlight/featured-girls` | admin | spotlight.view, spotlight.calendar.manage |  |  | `Admin\SpotlightController@featureGirl` |
| GET | `admin/spotlight/girls` | admin | spotlight.view, spotlight.calendar.manage | 30,1 |  | `Admin\SpotlightController@searchGirls` |
| POST | `admin/spotlight/settings` | admin | spotlight.view, spotlight.settings.manage |  | yes | `Admin\SpotlightController@updateSettings` |
| GET | `admin/stories` | admin | stories.view |  |  | `Admin\StoryController@index` |
| GET | `admin/stories/settings` | admin | stories.settings.manage |  |  | `Admin\StorySettingsController@show` |
| PUT | `admin/stories/settings` | admin | stories.settings.manage |  | yes | `Admin\StorySettingsController@update` |
| GET | `admin/stories/{story}` | admin | stories.view |  |  | `Admin\StoryController@show` |
| DELETE | `admin/stories/{story}` | admin | stories.view, stories.remove |  |  | `Admin\StoryController@destroy` |
| DELETE | `admin/stories/{story}/comments/{comment}` | admin | stories.view, stories.remove |  |  | `Admin\StoryController@removeComment` |
| GET | `admin/stories/{story}/media` | admin | stories.view |  |  | `Admin\StoryController@media` |
| PATCH | `admin/stories/{story}/status` | admin | stories.view |  |  | `Admin\StoryController@updateStatus` |
| PATCH | `admin/stories/{story}/visibility` | admin | stories.view, stories.remove |  |  | `Admin\StoryController@updateVisibility` |
| GET | `admin/story-reports` | admin | reports.review |  |  | `Admin\StoryReportController@index` |
| GET | `admin/story-reports/{report}` | admin | reports.review |  |  | `Admin\StoryReportController@show` |
| PATCH | `admin/story-reports/{report}/status` | admin | reports.review |  |  | `Admin\StoryReportController@updateStatus` |
| GET | `admin/users` | admin | users.view |  |  | `Admin\UserController@index` |
| POST | `admin/users/export` | admin | users.view, exports.create |  | yes | `Admin\UserController@export` |
| PATCH | `admin/users/order` | admin | users.view, users.update |  |  | `Admin\UserController@reorder` |
| GET | `admin/users/{user}` | admin | users.view |  |  | `Admin\UserController@show` |
| PATCH | `admin/users/{user}` | admin | users.view, users.update, users.profile.view |  |  | `Admin\UserController@update` |
| PATCH | `admin/users/{user}/coin-spending` | admin | wallets.adjust |  | yes | `Admin\UserController@updateCoinSpending` |
| PATCH | `admin/users/{user}/earnings-hold` | admin | withdrawals.approve |  | yes | `Admin\UserController@updateEarningsHold` |
| GET | `admin/users/{user}/edit` | admin | users.view, users.update, users.profile.view |  |  | `Admin\UserController@edit` |
| PATCH | `admin/users/{user}/explore-visibility` | admin | users.update |  |  | `Admin\UserController@updateExploreVisibility` |
| PATCH | `admin/users/{user}/host-plan` | admin | users.update | 30,1 | yes | `Admin\UserHostPlanController@update` |
| PATCH | `admin/users/{user}/host-plan-wait` | admin | users.update | 30,1 |  | `Admin\UserHostPlanController@resetWait` |
| PATCH | `admin/users/{user}/notifications` | admin | users.update |  |  | `Admin\UserController@updateNotifications` |
| POST | `admin/users/{user}/notify-offline` | admin | users.update | 20,1 |  | `Admin\HostPresenceAlertController@notifyOffline` |
| POST | `admin/users/{user}/notify-online` | admin | notifications.templates.manage | 20,1 | yes | `Admin\HostPresenceAlertController@notifyOnline` |
| PATCH | `admin/users/{user}/payout-account/verification` | admin | withdrawals.review, withdrawals.approve |  | yes | `Admin\WithdrawalController@updatePayoutVerification` |
| PATCH | `admin/users/{user}/presence` | admin | users.update |  |  | `Admin\UserController@updatePresence` |
| GET | `admin/users/{user}/profile-image` | admin | users.view, users.profile.view |  |  | `Admin\UserController@profileImage` |
| PATCH | `admin/users/{user}/status` | admin | users.suspend |  |  | `Admin\UserController@updateStatus` |
| PATCH | `admin/users/{user}/verification` | admin | users.update |  |  | `Admin\UserController@updateVerification` |
| GET | `admin/wallets` | admin | wallets.view |  |  | `Admin\WalletController@index` |
| GET | `admin/wallets/{wallet}` | admin | wallets.view |  |  | `Admin\WalletController@show` |
| PATCH | `admin/wallets/{wallet}/adjustments` | admin | wallets.view, wallets.adjust |  | yes | `Admin\WalletController@adjust` |
| GET | `admin/withdrawals` | admin | withdrawals.review |  |  | `Admin\WithdrawalController@index` |
| GET | `admin/withdrawals/{withdrawal}` | admin | withdrawals.review |  |  | `Admin\WithdrawalController@show` |
| GET | `admin/withdrawals/{withdrawal}/payout-details` | admin | withdrawals.review, withdrawals.approve |  | yes | `Admin\WithdrawalController@payoutDetails` |
| PATCH | `admin/withdrawals/{withdrawal}/settlement` | admin | withdrawals.review, withdrawals.approve |  | yes | `Admin\WithdrawalController@updateSettlement` |
| PATCH | `admin/withdrawals/{withdrawal}/status` | admin | withdrawals.review |  | yes | `Admin\WithdrawalController@updateStatus` |

### Other

| Method | URI | Auth | Admin permission | Throttle | MFA step-up | Action |
|---|---|---|---|---|---|---|
| GET|POST|PUT|PATCH|DELETE|OPTIONS | `/` | NONE |  |  |  | `Illuminate\Routing\RedirectController` |
| GET | `sanctum/csrf-cookie` | NONE |  |  |  | `Laravel\Sanctum\Http\Controllers\CsrfCookieController@show` |
| GET | `up` | NONE |  |  |  | `Closure` |
