# Realtime updates

The website keeps REST as its initial data source. Authenticated mutations enqueue small private `member.page.updated` events for affected members. Almost every payload is `{"resources": [...]}`, resource names only: mounted pages use those hints to re-fetch their own authorized REST data, so private records are not copied into broadcast payloads. The one exception is the presence patch described below.

## Presence patch (`members`)

When a member's online state changes, listings on other members' screens can be updated without refetching. Three paths trigger it: a girl's `PATCH /home/presence`, an admin presence change (`UserPresenceService`), and the automatic offline after missed calls (`MissedCallPresenceGuard`: three unanswered calls in a row, any callers, declines are neutral, `agora.host_auto_offline_after_missed`, `users.missed_call_streak`; the host gets one `call.auto_offline` notification that states the reason). That last one also sends the girl's own channel the resource `host_auto_offline`, so her app can tell her why she went offline.

Wire shape, `event: member.page.updated`, channel `private-App.Models.User.{recipientId}`:

```json
{ "resources": [], "members": [ { "id": 123, "online": false } ] }
```

- `id` is the member's user id (positive integer); `online` is the effective state a listing shows: for girls `presence_status === 'online'`, for boys always `true`. Nothing else is sent (no name, photo or plan).
- Per recipient, never shared. It is sent only on each recipient's own private channel (one broadcast carries up to 100 channels, so a recipient is subscribed to nothing but their own). It is never put on `App.Members.{role}`.
- Recipients: active members of the opposite role, seen in the last 24 hours (`users.last_seen_at`, see `PresencePayload::RECIPIENT_WINDOW_HOURS`), who meet the age rule, and who are not in a block relation with the member in either direction. A blocked member never learns the member's presence, and neither does anyone she blocked.
- Sent only when the member is listable to the opposite role (active, verified, `explore_visible`, boy/girl profile, age rule, usable city, not a paid host without a call plan, and for girls the current Host Terms accepted). Otherwise no `members` event is sent at all.
- A member who stops being listed is not announced; clients keep their usual resource refetch for that. Going offline while still listable sends `online: false`.
- `resources` is empty on purpose: the unchanged `member.page.updated` hint (`presence`, `explore`, `calls`, `home` on the shared audience channel and the member's own channel) still triggers the REST refetch, so old apps and the website behave exactly as before and are not asked to refetch twice. Clients that do not read `members` ignore the event.
- A member an admin hid (or who is otherwise unlistable) gets no presence patch. Rows that other pages keep for her (for example Favorites) refresh on the next REST refetch, which the unchanged resource hints still trigger.
- Only a real change fans out: saving the presence a member already had sends the usual hints but no `members` event. `PATCH /home/presence` is throttled to 20 requests per minute (`throttle:20,1,presence`, like `/home/communication`).
- When the recipients are girls (a boy is the changed member), only verified girls who accepted the current Host Terms are chosen, matching who may join `App.Members.girl`.
- Delivery is a queued job (`BroadcastMemberPresence`, queue worker required) that reads the member's state when it runs and broadcasts one `MemberPresencePatched` event per chunk of 100 recipients. A job already waiting for the same member absorbs repeated toggles, and jobs for one member never run at the same time (`WithoutOverlapping`).
- Cost: one presence change is about N/100 broadcasts, where N is the number of recently seen members of the opposite role, plus one recipient query per chunk. Members unseen for more than 24 hours are skipped and re-sync over REST when they open the app. Reverb must be able to publish 100-channel events.

## Spotlight (Featured) hints

No new wire shape: `member.page.updated` with `{"resources":["spotlight"]}` makes open homes refetch Spotlight. Sent when:
- a boy's booking includes today: girls' shared audience (`App.Members.girl`);
- an admin cancels a booking: the owner's own channel (`spotlight`, `home`, `wallet`) and the opposite role's shared audience (`spotlight`);
- an admin saves Spotlight settings: both shared audiences;
- an admin features a girl: unchanged (her channel and the boys' audience).
- The day rolls over in `spotlight_settings.timezone`: command `spotlight:announce-day` (scheduled every minute, `withoutOverlapping()->onOneServer()`) compares today with the cache key `spotlight:announced-day`, stores the new day and, only when a confirmed booking covers today or yesterday, tells that booking category's opposite-role audience. The first run after a cold cache only records the day. It needs `schedule:work` / the cron scheduler and a queue worker.

## Local setup

Run `php artisan install:broadcasting --reverb` when setting up a fresh checkout. Set `BROADCAST_CONNECTION=reverb` and provide `REVERB_APP_ID`, `REVERB_APP_KEY`, and `REVERB_APP_SECRET` in the backend environment. Set the same public key in the website's `VITE_REVERB_APP_KEY`; also set `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, and `VITE_REVERB_SCHEME` for the browser endpoint. Keep the app secret only on the backend. The website bootstraps Sanctum CSRF and uses a credentialed auth request for private channel subscriptions.

`composer dev` starts Laravel, its queue listener, Vite, and Reverb together. Broadcast jobs require a running queue worker. The private authorization endpoint is `/api/broadcasting/auth` and uses Sanctum plus the active-member check. The website subscribes to `App.Models.User.{id}` and `App.Members.{account_type}`; the latter is the viewer audience and only accepts members of that account type.

## Production

Run Reverb and a queue worker as supervised long-running processes. Serve Reverb through TLS (`wss`) behind the production reverse proxy, allow only the production website origin in `REVERB_ALLOWED_ORIGINS`, and build the website with the matching public key and WebSocket host, port, and scheme. Do not expose `REVERB_APP_SECRET` to the browser.

If the socket is unavailable, chat and incoming-call views use a 15-second REST fallback and reconcile when the tab becomes visible. Other views keep their initial REST loads and refresh when a WebSocket event arrives or reconnects.
