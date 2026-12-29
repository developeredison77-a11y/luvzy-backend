<?php

// Regenerates docs/api/mobile-v1.openapi.yaml from the live route table. Run from the backend root:
//   php artisan route:list --path=api/mobile --json -v > /tmp/mobile-routes.json
//   php docs/api/generate-mobile-openapi.php /tmp/mobile-routes.json > docs/api/mobile-v1.openapi.yaml
// Auth request bodies and shared schemas are declared below; other payloads are documented in the linked domain docs.
require 'vendor/autoload.php';
use App\Support\Safety\ReportCategories;
use Symfony\Component\Yaml\Yaml;

$routes = json_decode(file_get_contents($argv[1]), true);
$docs = ['auth' => 'notifications-and-customer-auth.md', 'calls' => 'payments-and-calls-api.md', 'wallet' => 'payments-and-calls-api.md', 'home' => 'stories-api.md', 'safety' => 'member-safety-account-api.md', 'account' => 'member-safety-account-api.md', 'host' => 'host-earnings-api.md', 'notifications' => 'notifications-and-customer-auth.md', 'referrals' => 'referrals-api.md'];
$bodies = [
    'auth/otp/request' => ['phone'],
    'auth/otp/verify' => ['phone', 'challenge_id', 'otp'],
    'auth/register' => ['phone', 'challenge_id', 'registration_token', 'name', 'city', 'account_type', 'adult_consent', 'terms_accepted?', 'notifications_enabled?', 'referral_code?'],
    'legal/acceptance' => ['terms_of_service_version', 'community_guidelines_version'],
    'profile/date-of-birth' => ['date_of_birth'],
    'safety/reports' => ['user_id', 'category', 'source?', 'call_id?', 'story_comment_id?', 'details?', 'block?', 'block_scope?', 'conversation_id?', 'message_ids?'],
    'home/stories/{story}/reports' => ['story_category', 'description?'],
    'auth/phone/link/request' => ['email', 'password', 'phone'],
    'auth/phone/link/verify' => ['phone', 'challenge_id', 'otp'],
    'wallet/play/orders' => ['package_id', 'idempotency_key'],
    'wallet/play/purchases' => ['purchase_token', 'product_id'],
    'devices' => ['fid', 'platform', 'app_version?', 'notifications_permission?', 'incoming_call_channel?', 'full_screen_intent?'],
];
$props = [
    'user_id' => ['type' => 'integer', 'description' => 'The reported member'],
    'date_of_birth' => ['type' => 'string', 'format' => 'date', 'description' => '18 to 110 years old'],
    'category' => ['type' => 'string', 'enum' => ReportCategories::memberCategories()],
    'story_category' => ['type' => 'string', 'enum' => ReportCategories::storyCategories()],
    'source' => ['type' => 'string', 'nullable' => true, 'enum' => ['profile', 'chat', 'call', 'random_match', 'story', 'story_comment'], 'description' => 'Where the report was made'],
    'call_id' => ['type' => 'integer', 'minimum' => 1, 'nullable' => true, 'description' => 'A call between the two members'],
    'story_comment_id' => ['type' => 'integer', 'minimum' => 1, 'nullable' => true, 'description' => 'A comment by the reported member on a story the reporter can see'],
    'details' => ['type' => 'string', 'nullable' => true, 'maxLength' => 1000],
    'description' => ['type' => 'string', 'nullable' => true, 'maxLength' => 1000],
    'block' => ['type' => 'boolean'],
    'block_scope' => ['type' => 'string', 'nullable' => true, 'enum' => ['chat', 'all']],
    'conversation_id' => ['type' => 'integer', 'nullable' => true, 'description' => 'Required with message_ids'],
    'message_ids' => ['type' => 'array', 'nullable' => true, 'maxItems' => 20, 'items' => ['type' => 'integer', 'minimum' => 1]],
    'phone' => ['type' => 'string', 'description' => 'Indian mobile number in E.164 form', 'example' => '+919876543210'],
    'challenge_id' => ['type' => 'string', 'format' => 'uuid'],
    'otp' => ['type' => 'string', 'pattern' => '^\d{6}$'],
    'registration_token' => ['type' => 'string', 'pattern' => '^\d{10}[A-Za-z0-9]{16}$', 'description' => 'One-time token from a 202 otp/verify response'],
    'name' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 120],
    'city' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 120],
    'account_type' => ['type' => 'string', 'enum' => ['boy', 'girl']],
    'adult_consent' => ['type' => 'boolean', 'description' => 'Must be accepted (true)'],
    'notifications_enabled' => ['type' => 'boolean'],
    'terms_accepted' => ['type' => 'boolean', 'description' => 'Send true when the member ticked the Terms of Service and Community Guidelines; recorded at sign-up. 403 `registration_blocked` when the number may not register.'],
    'terms_of_service_version' => ['type' => 'string', 'maxLength' => 40, 'description' => 'Current version from `member_terms.terms_of_service.current_version`; otherwise 422 `terms_outdated`'],
    'community_guidelines_version' => ['type' => 'string', 'maxLength' => 40, 'description' => 'Current version from `member_terms.community_guidelines.current_version`; otherwise 422 `terms_outdated`'],
    'referral_code' => ['type' => 'string', 'maxLength' => 32, 'description' => 'Optional referral code; send only for boy accounts. Any problem with it returns a generic 422 on this field.'],
    'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 255],
    'password' => ['type' => 'string', 'maxLength' => 255, 'format' => 'password'],
    'package_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Coin package id from GET /wallet/packages'],
    'idempotency_key' => ['type' => 'string', 'minLength' => 16, 'maxLength' => 64, 'pattern' => '^[A-Za-z0-9_-]+$', 'description' => 'Client-generated key; a replay returns the same order'],
    'purchase_token' => ['type' => 'string', 'minLength' => 20, 'maxLength' => 1024, 'pattern' => '^[A-Za-z0-9_][A-Za-z0-9._:-]{19,1023}$', 'description' => 'Google Play purchase token. Never echoed back or logged.'],
    'product_id' => ['type' => 'string', 'maxLength' => 140, 'pattern' => '^[a-z0-9][a-z0-9._]{0,139}$', 'description' => 'Play product id, `coins_<package code with - as _>`'],
    'fid' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 255, 'description' => 'Firebase registration id of this install (never returned by the API)'],
    'platform' => ['type' => 'string', 'enum' => ['android']],
    'app_version' => ['type' => 'string', 'maxLength' => 32],
    'notifications_permission' => ['type' => 'string', 'enum' => ['granted', 'denied', 'unknown'], 'description' => 'OS notification permission. Optional; omitted keeps the stored value. `denied` means the phone cannot ring.'],
    'incoming_call_channel' => ['type' => 'string', 'enum' => ['enabled', 'blocked', 'unknown'], 'description' => 'State of the Incoming calls notification channel. Optional; omitted keeps the stored value. `blocked` means the phone cannot ring.'],
    'full_screen_intent' => ['type' => 'string', 'enum' => ['granted', 'denied', 'unknown'], 'description' => 'Lock-screen call screen permission (Android 14+). Optional, diagnostics only: never decides whether she can ring.'],
];
$paths = [];
foreach ($routes as $r) {
    if (! str_starts_with($r['uri'], 'api/mobile/v1/')) {
        continue;
    }
    $rel = substr($r['uri'], strlen('api/mobile/v1/'));
    $path = '/'.$rel;
    $mw = $r['middleware'];
    $secured = in_array('auth:sanctum', $mw, true) || in_array('Illuminate\Auth\Middleware\Authenticate:sanctum', $mw, true);
    $throttles = array_values(array_map(fn ($m) => preg_replace('/^.*ThrottleRequests(WithRedis)?:/', '', $m), array_filter($mw, fn ($m) => str_contains($m, 'ThrottleRequests') || str_starts_with($m, 'throttle:'))));
    $name = $r['name'] ?? '';
    $canonical = str_starts_with($name, 'mobile.') ? substr($name, 7) : $name;
    $seg = explode('/', $rel)[0];
    $tag = ucfirst(str_replace('-', ' ', $seg));
    [$ctrl,$method] = array_pad(explode('@', $r['action']), 2, '__invoke');
    $short = preg_replace('/^.*\\\\/', '', $ctrl);
    foreach (explode('|', $r['method']) as $verb) {
        if ($verb === 'HEAD') {
            continue;
        }
        $op = [
            'tags' => [$tag],
            'operationId' => lcfirst(str_replace(['.', '-'], '_', $canonical ?: strtolower($verb).'_'.preg_replace('/\W+/', '_', $rel))).($verb === 'GET' || count(explode('|', $r['method'])) <= 2 ? '' : '_'.strtolower($verb)),
            'summary' => ucfirst(str_replace(['api.website.', 'api.app.', 'api.', '.', '-'], ['', '', '', ' ', ' '], $canonical ?: "$short $method")),
            'description' => "Handled by `$short@$method`. ".(in_array($seg, ['devices', 'push'], true) ? 'Mobile only (no website twin).' : 'Website twin: `'.($seg === 'auth' ? '/api/v1/app/auth/'.substr($rel, 5) : '/api/v1/'.$rel).'`.'),
            'x-route-name' => $name,
        ];
        if ($rel === 'wallet/packages') {
            $op['description'] .= ' Each package has `image_url`: an absolute, public (no auth), versioned URL of the optional pack image, or null. Each package also has `play_product_id` (the Google Play product id).';
        }
        if ($rel === 'app-status') {
            $op['description'] .= ' No auth. Returns `{data: {android: {maintenance, migration, update}, website: {maintenance, play_banner}, updated_at}}` with `Cache-Control: public, max-age=15`; re-read it on `member.page.updated` with resource `app_status`. While app maintenance is on every other mobile route (except logout, broadcasting auth and calls already in progress) answers 503 `{message, code: app_maintenance, maintenance}`; for a mandatory update, below `latest_version` (or `minimum_version` when no latest version is set; header `X-App-Version: x.y.z`, missing header passes) it answers 426 `{message, code: app_update_required, update}`. `android.update.mode` decides: `mandatory` blocks, `optional` never blocks and only offers `latest_version` (its `minimum_version` is null). `android.update.enabled` (boolean) is the ON/OFF switch of version checking: when false, `latest_version` and `minimum_version` are null and no 426 is ever returned.';
        }
        if ($verb === 'GET' && in_array($rel, ['home/stories/settings', 'home/profile/photo/status'], true)) {
            $op['description'] .= ' The response carries `upload_limits`: `{max_image_bytes: int, max_video_bytes: int, max_video_seconds: int, image_types: string[], image_extensions: string[], video_types: string[], video_extensions: string[]}`, the one upload policy for stories and profile photos (HEIC/HEIF are listed only when the server can decode them).';
        }
        if ($rel === 'home/stories/{story}/viewers') {
            $op['description'] .= ' Owner only (404 for others). Lists viewers newest first, 20 per page; the author, blocked members and members whose account is not active or who are under 18 are excluded.';
        }
        if (in_array($rel, ['chat/conversations', 'chat/conversations/{conversation}'], true)) {
            $op['description'] .= ' A conversation whose other member deleted the account stays readable: `participant.deleted` is true and `participant.handle` and `participant.photo` are null.';
        }
        if ($verb === 'GET' && in_array($rel, ['chat/conversations', 'chat/conversations/{conversation}', 'chat/conversations/{conversation}/messages'], true)) {
            $op['description'] .= ' A removed message has `removed: true` and `body` "".';
        }
        if ($rel === 'account/deletion') {
            $op['description'] .= ' Deletion is immediate and permanent; the response carries `data.erasure: "scheduled"`.';
        }
        if ($rel === 'legal/acceptance') {
            $op['description'] .= ' Returns `{member_terms: {status: accepted|required, terms_of_service: {current_version, accepted_version}, community_guidelines: {current_version, accepted_version}}}`; the sign-in and account payloads carry the same `member_terms`. 422 `terms_outdated` (with `member_terms`) when a version is not current.';
        }
        if ($rel === 'profile/date-of-birth') {
            $op['description'] .= ' For a member whose sign-in or account payload has `age_check: "required"`. 200 `{age_check, date_of_birth}`; 409 `date_of_birth_already_set` (change it in Edit profile) or `date_of_birth_under_review` (an administrator changed the date and has not confirmed it yet; show the message, the member cannot submit another). Until then member routes answer 403 `date_of_birth_required`, and 403 `age_restricted` for a confirmed age under 18.';
        }
        if ($throttles) {
            $op['x-rate-limit'] = $throttles;
        }
        if (! $secured) {
            $op['security'] = [];
        }
        preg_match_all('/\{(\w+)\??\}/', $rel, $m);
        foreach ($m[1] as $p) {
            $op['parameters'][] = ['name' => $p, 'in' => 'path', 'required' => true, 'schema' => in_array($p, ['conversation', 'call', 'giftRequest', 'story', 'comment', 'order', 'booking', 'notification', 'user', 'target'], true) ? ['type' => 'integer', 'minimum' => 1] : ['type' => 'string']];
        }
        if (isset($bodies[$rel])) {
            $req = [];
            $pp = [];
            foreach ($bodies[$rel] as $f) {
                $opt = str_ends_with($f, '?');
                $f = rtrim($f, '?');
                $pp[$f] = $props[$f];
                if (! $opt) {
                    $req[] = $f;
                }
            }
            // The story report field is also called `category`, with its own list.
            if (isset($pp['story_category'])) {
                $pp = ['category' => $pp['story_category']] + array_diff_key($pp, ['story_category' => true]);
                $req = array_map(fn ($f) => $f === 'story_category' ? 'category' : $f, $req);
            }
            $op['requestBody'] = ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => $req, 'properties' => $pp]]]];
        } elseif (in_array($verb, ['POST', 'PUT', 'PATCH'], true)) {
            $op['requestBody'] = ['required' => false, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'additionalProperties' => true]]]];
        }
        $ok = match (true) {
            $rel === 'auth/otp/request' || $rel === 'auth/phone/link/request' => ['202' => ['description' => 'Code sent (or demo code available in local/testing)', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/OtpChallenge']]]], '503' => ['description' => 'Sign-in codes unavailable (SMS not configured), or for otp/request the SMS provider could not deliver the code (errors.auth.otp_delivery_failed); the challenge is not kept', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]]],
            $rel === 'auth/otp/verify' => ['200' => ['description' => 'Signed in', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/AuthSession']]]], '202' => ['description' => 'New number verified; register with the returned token', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/RegistrationRequired']]]]],
            $rel === 'auth/register' => ['201' => ['description' => 'Account created and signed in', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/AuthSession']]]]],
            $rel === 'auth/phone/link/verify' => ['200' => ['description' => 'Phone linked and signed in', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/AuthSession']]]]],
            str_ends_with($rel, '/photo') || str_ends_with($rel, '/media') => ['200' => ['description' => 'Binary media (image or video)', 'content' => ['image/*' => ['schema' => ['type' => 'string', 'format' => 'binary']], 'video/*' => ['schema' => ['type' => 'string', 'format' => 'binary']]]]],
            $verb === 'POST' && $rel === 'wallet/play/purchases' => ['200' => ['$ref' => '#/components/responses/Json'], '202' => ['$ref' => '#/components/responses/Json']],
            $verb === 'POST' && in_array($rel, ['calls', 'support/requests', 'home/stories', 'host/withdrawals', 'spotlight/bookings', 'wallet/orders', 'wallet/demo-purchases', 'wallet/play/orders'], true) => ['201' => ['$ref' => '#/components/responses/Json'], '200' => ['$ref' => '#/components/responses/Json']],
            default => ['200' => ['$ref' => '#/components/responses/Json']],
        };
        $errs = ['422' => ['$ref' => '#/components/responses/ValidationError'], '429' => ['$ref' => '#/components/responses/TooManyRequests']];
        if ($rel === 'home/presence' && $verb === 'PATCH') {
            $op['description'] .= ' A girl going online without a phone that can ring gets 409 `{message, code: "ring_device_required", reason: no_device|notifications_denied|call_alerts_blocked}` and nothing changes. A girl in an ongoing call cannot change her status either way: 409 `{message, code: "presence_locked_in_call", online}` (`online` = her current status) and nothing changes until the call ends; a ringing call does not lock, and going offline still stops the ring. Boys are unaffected. `GET /home` returns `profile.call_readiness: {ready, reason}` for girls (null for boys).';
            $errs = ['409' => ['description' => 'ring_device_required: this girl has no phone that can ring; presence_locked_in_call: she is in an ongoing call', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]]] + $errs;
        }
        if ($rel === 'profile/date-of-birth') {
            $errs = ['409' => ['description' => 'date_of_birth_already_set', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]]] + $errs;
        }
        if ($rel === 'wallet/play/orders' && $verb === 'POST') {
            $op['description'] .= ' Android app only (iOS and the website get 403 `play_billing_disabled`). 409 `order_expired`: the replayed key expired, was credited or already has a purchase token. 429 `payments_paused` (with `Retry-After`).';
            $errs = ['409' => ['description' => 'order_expired: start a new order with a fresh idempotency key', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]]] + $errs;
        }
        if ($rel === 'wallet/play/purchases' && $verb === 'POST') {
            $op['description'] .= ' Android app only (403 `play_billing_disabled` otherwise). Own limiter `play-verify` (10 a minute). 422 `reason`: purchase_mismatch (also when the member has no open Play order for the token), purchase_cancelled, quantity_unsupported, test_purchase_refused (only local, testing and staging accept Play test purchases: production and any other environment refuse every one), live_purchase_refused (only production and the automated test environment accept live purchases: staging, local and any other environment take license-tester purchases only, so nothing is credited), order_closed (repeat welcome pack, a stale order older than 3 days, or an order whose package was switched off or changed: not credited, not consumed, Google refunds it). The 202 body is `{data: {order}}`. 502 `play_unavailable`: Google unreachable or not authorised; retry later.';
            $errs = ['502' => ['description' => 'play_unavailable: nothing was credited; retry later', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]]] + $errs;
        }
        if ($secured) {
            $errs = ['401' => ['$ref' => '#/components/responses/Unauthenticated'], '403' => ['$ref' => '#/components/responses/Forbidden'], '404' => ['$ref' => '#/components/responses/NotFound']] + $errs;
        }
        $op['responses'] = $ok + $errs;
        if (isset($docs[$seg])) {
            $op['externalDocs'] = ['description' => 'Payload details', 'url' => '../'.$docs[$seg]];
        }
        $paths[$path][strtolower($verb)] = $op;
    }
}
ksort($paths);
$jsonErr = fn ($d, $s) => ['description' => $d, 'content' => ['application/json' => ['schema' => ['$ref' => "#/components/schemas/$s"]]]];
$spec = [
    'openapi' => '3.0.3',
    'info' => ['title' => 'LUVZY Mobile API', 'version' => '1.0.0', 'description' => "Versioned API for the LUVZY Android/iOS app. Every member route shares its controller, validation, middleware and rate-limit counters with the website surface under `/api/v1` (one route file: `routes/api/member.php`), so business rules are identical. Breaking changes ship as `/api/mobile/v2`; v1 stays available for installed app versions.\n\nConventions:\n- JSON in and out (`Accept: application/json`). Bearer token from the auth endpoints (Laravel Sanctum); store it in secure storage.\n- Errors: `{message}` with an optional machine `code`; validation errors are Laravel's `{message, errors: {field: [..]}}`.\n- Lists are server-paginated (`page`/`per_page` or cursor fields as documented per domain).\n- Mutating member requests may return a `toast` object for UI feedback.\n- Media URLs in payloads (photos, story media) are absolute, bearer-authorised and opaque: use them as given. They may point at the shared `/api/v1` media routes, which stay stable while any mobile API version is live.\n- Optional header `X-Client-Platform: android|ios` is informational only (never a security boundary).\n- Realtime: Laravel Reverb private channels authorised at `POST /api/broadcasting/auth` with the same bearer token. `member.page.updated` carries `resources` (names to refetch) and, for a presence change, an optional per-recipient `members: [{id, online}]` on the recipient's own `App.Models.User.{id}` channel (see docs/realtime.md).\n- Coin purchases are disabled in the app (server flags + compile-time lock). Paid Agora calling stays behind `AGORA_PAID_ENFORCEMENT_VERIFIED`."],
    'servers' => [['url' => '{scheme}://{host}/api/mobile/v1', 'variables' => ['scheme' => ['default' => 'https', 'enum' => ['https', 'http']], 'host' => ['default' => 'api.example.com', 'description' => 'Backend host for the environment (LUVZY_API_BASE in the app)']]]],
    'security' => [['bearerAuth' => []]],
    'paths' => $paths,
    'components' => [
        'securitySchemes' => ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'Sanctum personal access token']],
        'schemas' => [
            'Error' => ['type' => 'object', 'required' => ['message'], 'properties' => ['message' => ['type' => 'string'], 'code' => ['type' => 'string', 'description' => 'e.g. verification_pending, host_terms_required, terms_acceptance_required, registration_blocked, date_of_birth_required, age_restricted'], 'toast' => ['$ref' => '#/components/schemas/Toast']]],
            'ValidationError' => ['type' => 'object', 'required' => ['message', 'errors'], 'properties' => ['message' => ['type' => 'string'], 'errors' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]]]],
            'Toast' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'enum' => ['success', 'warning']], 'title' => ['type' => 'string'], 'message' => ['type' => 'string', 'nullable' => true]]],
            'OtpChallenge' => ['type' => 'object', 'required' => ['challenge_id', 'message'], 'properties' => ['challenge_id' => ['type' => 'string', 'format' => 'uuid'], 'message' => ['type' => 'string']]],
            'RegistrationRequired' => ['type' => 'object', 'properties' => ['registration_required' => ['type' => 'boolean', 'enum' => [true]], 'challenge_id' => ['type' => 'string', 'format' => 'uuid'], 'registration_token' => ['type' => 'string'], 'message' => ['type' => 'string']]],
            'AuthSession' => ['type' => 'object', 'required' => ['user', 'token'], 'properties' => ['token' => ['type' => 'string', 'description' => 'Sanctum bearer token'], 'user' => ['type' => 'object', 'additionalProperties' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'profile_type' => ['type' => 'string', 'enum' => ['boy', 'girl'], 'nullable' => true], 'verification_status' => ['type' => 'string']]]]],
        ],
        'responses' => [
            'Json' => ['description' => 'Success', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'additionalProperties' => true]]]],
            'Error' => $jsonErr('Error', 'Error'),
            'Unauthenticated' => $jsonErr('Missing, invalid or revoked token', 'Error'),
            'Forbidden' => $jsonErr('Not allowed: inactive account, ownership/eligibility rule, `verification_pending`, `host_terms_required` or `terms_acceptance_required` (with `member_terms`; accept at POST /legal/acceptance), `date_of_birth_required` (POST /profile/date-of-birth) or `age_restricted`', 'Error'),
            'NotFound' => $jsonErr('Not found (generic body; never reveals which model was probed)', 'Error'),
            'ValidationError' => $jsonErr('Validation failed', 'ValidationError'),
            'TooManyRequests' => $jsonErr('Rate limited; honour Retry-After', 'Error'),
        ],
    ],
];
echo "# GENERATED from `php artisan route:list --path=api/mobile --json -v`, then reviewed. Keep in step with routes/api/mobile.php\n# and routes/api/member.php; tests/Feature/MobileApi/MobileApiRoutesTest.php fails when a route is missing here.\n";
echo preg_replace('/^(\s+)(\d{3}):$/m', "$1'$2':", Yaml::dump($spec, 12, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
