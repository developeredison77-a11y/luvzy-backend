# APITxT delivery webhook: owner setup steps

Code side is complete and tested. The steps below need APITxT dashboard access and production configuration, so the owner must do them.

## 1. Generate the token

```
php -r "echo bin2hex(random_bytes(24));"
```

This prints 48 hex characters. The token must be 32-128 characters from `[A-Za-z0-9_-]`. Do not paste it into chat, tickets or git.

## 2. Set it in production

1. Add `APITXT_WEBHOOK_TOKEN=<token>` to the production `.env`.
2. Run `php artisan config:cache`.
3. Run `php artisan queue:restart` so workers load the new config.

While the token is empty or shorter than 32 characters, the endpoint answers 404 and the admin page shows "webhook not configured".

## 3. Register the callback URL in the APITxT dashboard

```
https://<api-domain>/api/v1/sms/apitxt/delivery-reports/<token>
```

- Route: `POST /v1/sms/apitxt/delivery-reports/{token}` in `routes/api_sms.php`, under the default `/api` prefix.
- Method: POST.
- Body: both formats are accepted. Form field `data` (JSON string) or a JSON body (`{"data": [...]}` or a bare list). Each item is `{"requestId": "...", "report": [{"status": "...", "desc": "...", "failedReason": "...", "date": "YYYY-MM-DD HH:MM:SS"}]}`. Body limit is 256 KB; multipart is refused.
- No signature header exists, so the token in the path is the only credential. The route is throttled to 600 requests a minute, and wrong tokens are limited to 30 a minute per IP.

## 4. Verify

1. Send one OTP to a test number.
2. Open the admin page `/admin/accounts-analytics?tab=apitxt`.
3. "Delivery webhook last received" must show a recent time, and the row's delivery status must change from pending.
4. If SMS were sent in the last 24 hours (ignoring the most recent hour) and no report arrived, the page shows a warning: check the URL and token.

## 5. Status handling (for reference)

- Delivered: DELIVERED, DELIVRD, SUCCESS, SUCCESSFUL. Failed: FAILED, UNDELIVERED, UNDELIV, REJECTED, REJECTD, DELETED, EXPIRED, BLOCKED, DND, ERROR.
- Interim (row stays pending): ACCEPTD, ACCEPTED, ENROUTE, SUBMITTED, PENDING, BUFFERED, QUEUED. UNKNOWN and any other value become "unknown".
- A final status is never downgraded by a later interim or unknown report.
- Rows sent without a `request_id` are stored as unknown (reason `no_request_id`) because no report can match them.
- The hourly command `sms:expire-stale-delivery` moves rows still pending after 72 hours to unknown. It covers every SMS provider on purpose: only APITxT has a delivery webhook, so other providers' rows would otherwise stay pending forever. Run `php artisan schedule:list` to confirm it is registered; the server cron must run `schedule:run`.

## 6. DLT template wording (owner action)

OTP codes are valid for **5 minutes** (`OtpChallengeService`, login and link OTPs). The DLT template text held in the APITxT/DLT portal reportedly says 10 minutes, so users see codes expire at minute 5.

We did not extend the validity. A short OTP lifetime narrows the window for brute-force guessing and interception, and no security reason justifies a longer one. The 10-minute value in the code is a different thing: the registration token window after a correct code.

Owner steps:
1. In the DLT portal, edit (or register a new) OTP template so the text says the code expires in 5 minutes.
2. Get the template approved, then update the template ID in the production `.env` (`APITXT_OTP_TEMPLATE_ID`) and in the APITxT dashboard if it keeps its own copy.
3. Run `php artisan config:cache`, then send a test OTP and check the wording.

## 7. Security note (SEC-M-05)

The token is part of the URL path, so it appears in web server access logs. Mask the path in the nginx log format, for example map the URI with a regex and log the masked value instead of `$request_uri`:

```
map $request_uri $loggable_uri {
    ~^(?<prefix>/api/v1/sms/apitxt/delivery-reports/).+ "${prefix}[token]";
    default $request_uri;
}
```

Use `$loggable_uri` in the `log_format`. Replace `"$request"` as well, because nginx's default `combined` format logs the full request line (which contains the path), for example:

```
log_format masked '$remote_addr - $remote_user [$time_local] '
                  '"$request_method $loggable_uri $server_protocol" $status $body_bytes_sent '
                  '"$http_referer" "$http_user_agent"';
access_log /var/log/nginx/access.log masked;
```

`error_log` cannot be masked this way, and PHP-FPM or an error tracker may also record the URL; keep those logs private. If the token leaks (logs, screenshots, chat), generate a new one, repeat steps 2 and 3, and remove the old URL from the APITxT dashboard.
