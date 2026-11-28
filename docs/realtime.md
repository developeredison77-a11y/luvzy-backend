# Realtime updates

The website keeps REST as its initial data source. Authenticated mutations enqueue small private `member.page.updated` events for affected members; event payloads contain resource names only. Mounted pages use those hints to re-fetch their own authorized REST data. This avoids page reloads and prevents private records from being copied into broadcast payloads.

## Local setup

Run `php artisan install:broadcasting --reverb` when setting up a fresh checkout. Set `BROADCAST_CONNECTION=reverb` and provide `REVERB_APP_ID`, `REVERB_APP_KEY`, and `REVERB_APP_SECRET` in the backend environment. Set the same public key in the website's `VITE_REVERB_APP_KEY`; also set `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, and `VITE_REVERB_SCHEME` for the browser endpoint. Keep the app secret only on the backend. The website bootstraps Sanctum CSRF and uses a credentialed auth request for private channel subscriptions.

`composer dev` starts Laravel, its queue listener, Vite, and Reverb together. Broadcast jobs require a running queue worker. The private authorization endpoint is `/api/broadcasting/auth` and uses Sanctum plus the active-member check. The website subscribes to `App.Models.User.{id}` and `App.Members.{account_type}`; the latter is the viewer audience and only accepts members of that account type.

## Production

Run Reverb and a queue worker as supervised long-running processes. Serve Reverb through TLS (`wss`) behind the production reverse proxy, allow only the production website origin in `REVERB_ALLOWED_ORIGINS`, and build the website with the matching public key and WebSocket host, port, and scheme. Do not expose `REVERB_APP_SECRET` to the browser.

If the socket is unavailable, chat and incoming-call views use a 15-second REST fallback and reconcile when the tab becomes visible. Other views keep their initial REST loads and refresh when a WebSocket event arrives or reconnects.
