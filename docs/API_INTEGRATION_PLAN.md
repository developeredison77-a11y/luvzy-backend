# API integration plan

The client application explicitly uses local demo state and has no configured API. The backend admin work will keep domain services independent of Inertia so Flutter and the public React site can use the same approved business workflows later.

1. Agree versioned contracts and identity model with the client before creating public endpoints.
2. Define authentication/session/token strategy, account type, age/consent, verification, privacy and error envelopes.
3. Define resource contracts for profile/discovery, stories, interests, chats, calls, notifications and wallet/earnings only as backend integrations are approved.
4. Keep payment, payout and call provider state behind adapters; record provider references and verified callbacks. Never accept client claims as settlement.
5. Require idempotency on financial mutations and authenticated authorization on every resource operation.
6. Use API Resources and domain services; do not expose admin routes or unfinished admin data models publicly.
7. Contract tests and OpenAPI documentation are added with each approved endpoint, not as speculative endpoints.

Current status: API contract and external providers absent. Admin story tables accept no public writes yet; story moderation and story report review use metadata only. Notification templates are in-app drafts only and are not exposed to clients or a delivery provider. User-report evidence/identity access is an audited admin operation, not a public API contract. Admin domain work must not imply client or provider integration.
