# Agora paid-calling staging gate

Status: **BLOCKED**. Keep `AGORA_PAID_ENFORCEMENT_VERIFIED=false`. This document is a test plan and configuration checklist, not evidence that Agora enforced a paid boundary.

## Owner-provided isolated project

Use a separate Agora project that contains only synthetic LUVZY accounts and test media. Do not reuse live credentials or actual customer calls. In Agora Console, enable App Certificate token authentication and **Co-host token authentication** for the RTC project. The latter is required for the audio/video publish privileges in the issued tokens to take effect. Confirm the installed Web and Flutter RTC SDKs support AccessToken2. [Agora token and Co-host documentation](https://docs.agora.io/en/realtime-media/rtc/build/authenticate-users/deploy-token-server).

Supply these values through the staging server's private environment manager, never source control or chat:

| Variable | Source and purpose | Local state on 2026-11-28 |
| --- | --- | --- |
| `AGORA_APP_ID` | Isolated RTC project's App ID | Present, isolation unconfirmed |
| `AGORA_APP_CERTIFICATE` | Matching RTC App Certificate | Present, isolation unconfirmed |
| `AGORA_CUSTOMER_ID` | Agora Console RESTful API key's Customer ID | Missing |
| `AGORA_CUSTOMER_SECRET` | Matching RESTful API Customer Secret | Missing |
| `AGORA_NCS_SECRET` | RTC Notifications webhook signing secret | Missing |
| `AGORA_PAID_ENFORCEMENT_VERIFIED` | Release gate; stays `false` until the matrix below passes | Missing, so defaults to `false` |

`AGORA_REST_BASE_URL` defaults to `https://api.agora.io` and `AGORA_TOKEN_TTL_SECONDS` defaults to `3600`; neither optional override is currently set locally. The REST key pair authorizes the server-side channel ban request, not a client API request. [Agora REST authentication](https://docs.agora.io/en/api-reference/api-ref/rtc/authentication), [Agora channel management reference](https://docs.agora.io/en/realtime-media/rtc/reference/channel-management-api).

Configure an **RTC** Notifications webhook (not a Cloud Recording or Media Gateway webhook) at `https://<staging-host>/api/v1/agora/notifications`. Put its signing secret in `AGORA_NCS_SECRET`. Select user-leave events matching event types `104` and `108` as supported by that project, run the Console health check, then verify a signed real leave callback against a synthetic call. The backend accepts `Agora-Signature-V2` HMAC-SHA256 and ignores other event types. Confirm the actual event payload and timing in the isolated project before relying on it for reconciliation. [Agora Notifications overview and signature format](https://docs.agora.io/en/realtime-media/cloud-recording/build/handle-events/receive-notifications) documents the common NCS envelope and signing process; the product selection and RTC event subscription must be confirmed in Console.

## Provider acceptance matrix

Record provider request IDs, timestamps, call IDs, wallet/ledger snapshots and screenshots in a private staging evidence location. Keep credentials and raw RTC tokens out of the evidence. Run audio and video separately with two synthetic participants and isolated browser/device sessions:

1. Website↔website, website↔Android and Android↔Android: incoming, accept, reject, cancel, establish, bidirectional audio/video, permissions, hang-up, interruption and reconnect. Android testing requires a connected device or emulator.
2. Unauthorized participant: direct private channel join using no token, the wrong UID, another channel's token, an expired token and a revoked/ended call. All must fail at Agora, not merely at LUVZY's API.
3. Audio-priced call: attempt to publish camera from a modified client. Confirm Agora refuses it while microphone audio still works. This depends on Co-host token authentication being active.
4. One funded interval, exact funded boundary, exhausted balance, second device, concurrent chat debit and delayed heartbeat: verify server charges at the configured host rate, emits termination to both clients, stops new token renewal and removes **both** participants' media at or before the funded entitlement boundary. Verify no negative wallet, duplicate debit or duplicate host earning.
5. Channel ban: verify `POST /dev/v1/kicking-rule` with `appid`, `cname`, `time` and `privileges:["join_channel"]` succeeds; then prove the active users are removed and cannot rejoin. The request shape was corrected against [Agora's published channel-management example](https://github.com/AgoraIO/docs-portal/blob/main/content/docs/en/realtime-media/iot/reference/channel-management-rest-api.mdx). Token expiry and ban are separate controls; neither is assumed effective from a mocked HTTP success.
6. NCS leave, duplicate notice, late notice and lost client disconnect: verify call state, reversals, wallet, host receivable and retries against real event timestamps. Simulate a REST ban failure and verify the funded token expiry still stops media.

The product must remain **NOT READY** if any provider-side join, publish, expiry or kick result differs from this matrix. Only after recorded provider evidence and independent review may the owner set `AGORA_PAID_ENFORCEMENT_VERIFIED=true` in the isolated environment for a final controlled test. Production enablement needs a separate release decision.
