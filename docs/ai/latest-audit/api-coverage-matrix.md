# API coverage matrix — 2026-11-29

Generated from `php artisan route:list --json --path=api` (118 routes). Two evidence columns:

- **Browser**: request count for that method and route in the isolated stack's `php -S` access log during the 2026-11-28/29 website workflow runs (W1-W9, AUD-029 measurement). The log has no status codes. A hit means the route was exercised inside a workflow the ui-verifier reported as PASS, not that every call succeeded.
- **Feature tests**: test classes that call the route. A script matched literal paths and `route('api...')` names; interpolated paths were checked by hand (PhoneLinkApiTest, random-call photo).

Summary: 65 routes have both; 48 have feature tests only; 4 browser only (`GET host/payout-account`, `GET spotlight`, `GET spotlight/availability`, `GET spotlight/bookings`); **1 has neither: member `DELETE home/stories/{story}/comments/{comment}`** (the admin comment delete is tested separately).

Not covered by this matrix: live Agora calls (paid calls gated, owner credentials missing), the payment gateway (excluded), and Twilio delivery.

Backend full suite at this point: 1137 tests/20915 assertions, 1 failure = known Windows Defender case (AUD-023). The full suite is not declared passing.

| Method | URI | Browser | Feature tests |
|---|---|---|---|
| `GET|POST` | `api/broadcasting/auth` | yes (197) | HostTermsAcceptanceTest, MemberVerificationGateTest, RealtimeBroadcastingTest |
| `POST` | `api/v1/account/deletion` | no | AccountDeletionTest, HostTermsLockCoverageTest, QaAdversarialTest |
| `POST` | `api/v1/agora/notifications` | no | AgoraNotificationWebhookTest |
| `POST` | `api/v1/app/auth/logout` | yes (1) | HostTermsAcceptanceTest, MemberVerificationGateTest |
| `GET` | `api/v1/app/auth/me` | yes (2) | HostTermsAcceptanceTest, MemberVerificationGateTest |
| `POST` | `api/v1/app/auth/otp/request` | yes (1) | AppCustomerRegistrationTest, WalletApiTest |
| `POST` | `api/v1/app/auth/otp/verify` | yes (1) | AppCustomerRegistrationTest, WalletApiTest |
| `POST` | `api/v1/app/auth/phone/link/request` | no | PhoneLinkApiTest |
| `POST` | `api/v1/app/auth/phone/link/verify` | no | PhoneLinkApiTest |
| `POST` | `api/v1/app/auth/register` | yes (1) | AppCustomerRegistrationTest, WalletApiTest |
| `POST` | `api/v1/auth/login` | no | AccountDeletionTest |
| `POST` | `api/v1/auth/logout` | no | CustomerNotificationIntegrationTest, HostTermsAcceptanceTest, MemberVerificationGateTest +1 |
| `GET` | `api/v1/auth/me` | yes (218) | AccountDeletionTest, ActiveMemberMiddlewareTest, AdminMemberSettingsTest +4 |
| `POST` | `api/v1/auth/register` | no | CustomerNotificationIntegrationTest, HostTermsAcceptanceTest, MemberVerificationGateTest |
| `GET` | `api/v1/calls` | yes (2) | ActiveMemberMiddlewareTest, CallApiTest, QaAdversarialCallsTest +1 |
| `POST` | `api/v1/calls` | yes (2) | CallApiTest, CallBalanceExhaustionTest, CallBillingTest +11 |
| `GET` | `api/v1/calls/config` | yes (1) | CallApiTest |
| `GET` | `api/v1/calls/incoming` | yes (254) | CallApiTest |
| `GET` | `api/v1/calls/{call}` | yes (255) | CallApiTest, CallBalanceExhaustionEdgeTest, CallBalanceExhaustionTest +5 |
| `DELETE` | `api/v1/calls/{call}` | no | CallApiTest, CallBroadcastScopeTest, QaCallHistoryHideTest |
| `POST` | `api/v1/calls/{call}/accept` | no | AgoraChannelBanTest, AgoraNotificationWebhookTest, CallApiTest +5 |
| `POST` | `api/v1/calls/{call}/cancel` | no | AgoraChannelBanTest, CallApiTest, CallBroadcastScopeTest +3 |
| `POST` | `api/v1/calls/{call}/end` | no | AgoraChannelBanTest, AgoraNotificationWebhookTest, CallApiTest +8 |
| `POST` | `api/v1/calls/{call}/heartbeat` | no | AgoraChannelBanTest, AgoraNotificationWebhookTest, CallApiTest +5 |
| `POST` | `api/v1/calls/{call}/reject` | no | AgoraChannelBanTest, CallApiTest, MissedCallPresenceGuardTest +1 |
| `POST` | `api/v1/calls/{call}/token` | no | CallApiTest, CallHardeningTest, CallPaidContainmentTest +1 |
| `GET` | `api/v1/chat/conversations` | yes (395) | ChatEligibilityTest, ChatReceiptsTest, StoryHardeningTest |
| `POST` | `api/v1/chat/conversations` | yes (26) | AgeRuleConsistencyTest, ChatCoinFlowTest, ChatEligibilityTest +8 |
| `GET` | `api/v1/chat/conversations/{conversation}` | yes (357) | ChatCoinFlowTest, ChatMessagingTest, ChatMoneySecurityTest +2 |
| `POST` | `api/v1/chat/conversations/{conversation}/extensions` | yes (8) | ChatCoinFlowTest, ChatMessagingTest, ChatMoneySecurityTest +3 |
| `GET` | `api/v1/chat/conversations/{conversation}/messages` | yes (291) | ChatMessagingTest, ChatMoneySecurityTest, ChatReceiptsTest |
| `POST` | `api/v1/chat/conversations/{conversation}/messages` | yes (92) | ChatCoinFlowTest, ChatMessagingTest, ChatMoneySecurityTest +5 |
| `PATCH` | `api/v1/chat/conversations/{conversation}/read` | yes (104) | ChatMessagingTest, ChatMoneySecurityTest, ChatReceiptsTest |
| `GET` | `api/v1/chat/unread-count` | yes (643) | ChatMessagingTest, ChatReceiptsTest |
| `GET` | `api/v1/documents/{document}` | no | UntestedApiRoutesTest |
| `GET` | `api/v1/home` | yes (126) | AgeRuleConsistencyTest, HostTermsAcceptanceTest, HostTermsExposureTest +7 |
| `GET` | `api/v1/home/active-girls` | no | HostCallPlanManagementTest, UntestedApiRoutesTest |
| `PUT` | `api/v1/home/active-girls/{profileKey}/like` | no | UntestedApiRoutesTest |
| `GET` | `api/v1/home/active-girls/{profileKey}/photo` | no | UntestedApiRoutesTest |
| `GET` | `api/v1/home/active-profiles` | yes (49) | AdminMemberSettingsTest, AgeRuleConsistencyTest, ChatEligibilityTest +7 |
| `PUT` | `api/v1/home/active-profiles/{profileKey}/interest` | no | LikesRealtimeTest, MemberNotificationEventsTest, QaStoriesRound2Test +1 |
| `PUT` | `api/v1/home/active-profiles/{profileKey}/like` | no | ExploreInteractionStateTest, LikesRealtimeTest, MemberNotificationEventsTest +3 |
| `GET` | `api/v1/home/active-profiles/{profileKey}/photo` | yes (209) | QaStoriesRound2Test, StoryHardeningTest, UntestedApiRoutesTest |
| `GET` | `api/v1/home/explore` | yes (30) | AdminMemberSettingsTest, AgeRuleConsistencyTest, ChatEligibilityTest +9 |
| `GET` | `api/v1/home/favorites` | no | ExploreInteractionStateTest, QaStoriesRound2Test, QaStoriesVisibilityTest +2 |
| `PUT` | `api/v1/home/interactions/{target}` | yes (2) | AgeRuleConsistencyTest, ExploreInteractionStateTest, LikesRealtimeTest +10 |
| `GET` | `api/v1/home/likes-received` | yes (106) | LikesRealtimeTest, LikesReceivedApiTest |
| `POST` | `api/v1/home/posts` | no | WebsiteHomeApiTest |
| `PATCH` | `api/v1/home/presence` | yes (1) | AdminMemberSettingsTest, AgeRuleConsistencyTest, GirlOnlineAlertsTest +5 |
| `PATCH` | `api/v1/home/profile` | yes (2) | HostTermsExposureTest, WebsiteHomeApiTest |
| `POST` | `api/v1/home/profile/photo` | yes (1) | QaStoriesRound2Test, StoryHardeningTest, StoryInstantPublishAndAdminVisibilityTest |
| `GET` | `api/v1/home/profile/photo/status` | yes (17) | UntestedApiRoutesTest |
| `GET` | `api/v1/home/profiles/{member}` | yes (7) | ExploreInteractionStateTest, LikesReceivedApiTest, MemberHandlesTest +5 |
| `GET` | `api/v1/home/profiles/{user}/photo` | yes (195) | CallApiTest, DefaultProfilePhotoTest, MemberSafetyApiTest +3 |
| `GET` | `api/v1/home/random-call-profiles` | no | HostCallPlanManagementTest, QaStoriesRound2Test, StoryHardeningTest |
| `GET` | `api/v1/home/random-call-profiles/{profileKey}/photo` | no | StoryInstantPublishAndAdminVisibilityTest (data provider) |
| `GET` | `api/v1/home/stories` | yes (30) | ExploreInteractionStateTest, QaStoriesAgeRuleTest, QaStoriesVisibilityTest +5 |
| `POST` | `api/v1/home/stories` | yes (1) | QaStoriesRound2Test, QaStoriesVisibilityTest, StoryHardeningTest +2 |
| `GET` | `api/v1/home/stories/mine` | yes (30) | QaStoriesAgeRuleTest, QaStoriesVisibilityTest, StoryDynamicTest +3 |
| `GET` | `api/v1/home/stories/settings` | yes (42) | QaStoriesVisibilityTest, StoryInstantPublishAndAdminVisibilityTest |
| `GET` | `api/v1/home/stories/{story}` | yes (72) | QaStoriesAgeRuleTest, QaStoriesRound2Test, QaStoriesVisibilityTest +4 |
| `DELETE` | `api/v1/home/stories/{story}` | no | StoryDynamicTest, StoryInstantPublishAndAdminVisibilityTest |
| `GET` | `api/v1/home/stories/{story}/comments` | yes (2) | QaStoriesAgeRuleTest, QaStoriesVisibilityTest, StoryInstantPublishAndAdminVisibilityTest +1 |
| `POST` | `api/v1/home/stories/{story}/comments` | yes (1) | MemberNotificationEventsTest, QaStoriesAgeRuleTest, QaStoriesVisibilityTest +3 |
| `DELETE` | `api/v1/home/stories/{story}/comments/{comment}` | no | **none found** |
| `GET` | `api/v1/home/stories/{story}/comments/{comment}/replies` | no | StoryInstantPublishAndAdminVisibilityTest, StoryRound3Test |
| `POST` | `api/v1/home/stories/{story}/comments/{comment}/replies` | no | MemberNotificationEventsTest, StoryInstantPublishAndAdminVisibilityTest, StoryRound3Test |
| `GET` | `api/v1/home/stories/{story}/media` | yes (13) | QaStoriesAgeRuleTest, QaStoriesRound2Test, QaStoriesVisibilityTest +3 |
| `PUT` | `api/v1/home/stories/{story}/reaction` | yes (1) | MemberNotificationEventsTest, QaStoriesAgeRuleTest, StoryDynamicTest +2 |
| `POST` | `api/v1/home/stories/{story}/reports` | yes (1) | QaStoriesRound2Test, QaStoriesVisibilityTest, StoryDynamicTest +3 |
| `POST` | `api/v1/home/stories/{story}/view` | yes (1) | QaStoriesAgeRuleTest, StoryDynamicTest, StoryInstantPublishAndAdminVisibilityTest +1 |
| `POST` | `api/v1/host-terms/acceptance` | yes (1) | HostTermsAcceptanceTest, HostTermsExposureTest, HostTermsLockCoverageTest |
| `GET` | `api/v1/host/earnings/chart` | yes (4) | CallBillingTest, HostEarningsApiTest |
| `GET` | `api/v1/host/earnings/overview` | yes (4) | CallBillingTest, HostEarningsApiTest, HostTermsExposureTest |
| `GET` | `api/v1/host/earnings/statistics` | yes (4) | CallBillingTest, HostEarningsApiTest |
| `GET` | `api/v1/host/earnings/transactions` | no | CallBillingTest, CallLateLeaveReconciliationTest, HostEarningsApiTest |
| `GET` | `api/v1/host/payout-account` | yes (4) | **none found** |
| `POST` | `api/v1/host/payout-account` | yes (1) | HostEarningsApiTest, HostTermsExposureTest |
| `GET` | `api/v1/host/plans` | no | GirlHostPlansTest, HostCallPlanManagementTest |
| `GET` | `api/v1/host/plans/current` | no | AdminHostPlanToolsTest, GirlHostPlansTest |
| `PUT` | `api/v1/host/plans/selection` | no | AdminHostPlanToolsTest, GirlHostPlansTest, HostCallPlanManagementTest +2 |
| `POST` | `api/v1/host/withdrawals` | yes (2) | HostEarningsApiTest, HostTermsExposureTest |
| `GET` | `api/v1/host/withdrawals` | yes (4) | HostEarningsApiTest |
| `GET` | `api/v1/host/withdrawals/eligibility` | yes (4) | HostEarningsApiTest |
| `PATCH` | `api/v1/notification-preferences` | no | UntestedApiRoutesTest |
| `GET` | `api/v1/notifications` | yes (481) | AccountDeletionTest, ActiveMemberMiddlewareTest, AgeRuleConsistencyTest +10 |
| `PATCH` | `api/v1/notifications/read-all` | yes (4) | UntestedApiRoutesTest |
| `PATCH` | `api/v1/notifications/{notification}/read` | no | CustomerNotificationIntegrationTest |
| `POST` | `api/v1/payments/razorpay/webhook` | no | MoneyHardeningTest, PaymentWebhookHardeningTest, QaAdversarialTest +1 |
| `GET` | `api/v1/safety/blocked` | no | MemberSafetyApiTest |
| `DELETE` | `api/v1/safety/blocked/{user}` | no | MemberSafetyApiTest, QaAdversarialTest, QaStoriesRound2Test +1 |
| `POST` | `api/v1/safety/reports` | yes (1) | MemberSafetyApiTest, QaAdversarialTest |
| `GET` | `api/v1/spotlight` | yes (51) | **none found** |
| `GET` | `api/v1/spotlight/availability` | yes (18) | **none found** |
| `POST` | `api/v1/spotlight/bookings` | yes (1) | SpotlightBookingTest |
| `GET` | `api/v1/spotlight/bookings` | yes (50) | **none found** |
| `GET` | `api/v1/spotlight/bookings/{booking}/photo` | no | UntestedApiRoutesTest |
| `GET` | `api/v1/spotlight/current` | yes (44) | SpotlightBookingTest |
| `POST` | `api/v1/spotlight/quote` | yes (1) | SpotlightBookingTest |
| `GET` | `api/v1/support/requests` | yes (12) | HostTermsAcceptanceTest, MemberVerificationGateTest, SupportChatTest +1 |
| `POST` | `api/v1/support/requests` | yes (1) | HostTermsLockCoverageTest, MemberVerificationGateTest, SupportChatTest +1 |
| `GET` | `api/v1/support/requests/{supportRequest}` | yes (7) | SupportChatTest, SupportReferenceTest |
| `POST` | `api/v1/support/requests/{supportRequest}/messages` | yes (1) | SupportChatTest, SupportReferenceTest |
| `PATCH` | `api/v1/support/requests/{supportRequest}/read` | yes (1) | SupportChatTest, SupportReferenceTest |
| `GET` | `api/v1/wallet` | yes (114) | ActiveMemberMiddlewareTest, HostTermsAcceptanceTest, MemberVerificationGateTest +3 |
| `POST` | `api/v1/wallet/demo-purchases` | no | MoneyHardeningTest, WalletApiTest |
| `GET` | `api/v1/wallet/orders` | no | QaAdversarialTest, RazorpayCoinPurchaseTest |
| `POST` | `api/v1/wallet/orders` | no | PaymentWebhookHardeningTest, QaAdversarialTest, RazorpayCoinPurchaseTest |
| `GET` | `api/v1/wallet/orders/{order}` | no | QaAdversarialTest, RazorpayCoinPurchaseTest |
| `POST` | `api/v1/wallet/orders/{order}/failure` | no | PaymentWebhookHardeningTest, QaAdversarialTest, RazorpayCoinPurchaseTest |
| `POST` | `api/v1/wallet/orders/{order}/verify` | no | PaymentWebhookHardeningTest, QaAdversarialTest, RazorpayCoinPurchaseTest |
| `GET` | `api/v1/wallet/packages` | no | WalletApiTest |
| `GET` | `api/v1/wallet/transactions` | no | ActiveMemberMiddlewareTest, CallLateLeaveReconciliationTest, QaAdversarialTest +1 |
| `POST` | `api/v1/website/auth/otp/request` | yes (32) | MemberVerificationGateTest, ProductionHardeningTest, WebsiteOtpAuthTest |
| `POST` | `api/v1/website/auth/otp/verify` | yes (27) | MemberVerificationGateTest, ProductionHardeningTest, WebsiteOtpAuthTest |
| `POST` | `api/v1/website/auth/phone/link/request` | no | PhoneLinkApiTest |
| `POST` | `api/v1/website/auth/phone/link/verify` | no | PhoneLinkApiTest |
| `POST` | `api/v1/website/auth/register` | no | MemberVerificationGateTest, WebsiteOtpAuthTest |
