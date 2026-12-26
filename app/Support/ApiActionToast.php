<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

final class ApiActionToast
{
    /** Background calls that succeed without anything worth telling the member (a failure still warns). */
    private const SILENT_ON_SUCCESS = [
        'api.website.home.stories.view',
        'api.calls.heartbeat',
        'api.calls.token',
        'api.calls.random-match',
        'api.chat.conversations.open',
        'api.chat.conversations.read',
        'api.chat.messages.store',
        'api.website.spotlight.quote',
        // Contact us shows its own confirmation and the sent message in the conversation.
        'api.support.requests.store',
        'api.support.messages.store',
        'api.support.requests.read',
    ];

    public static function make(Request $request, int $status, array $body): ?array
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }

        $success = $status >= 200 && $status < 300;
        $route = ApiRoutes::canonicalName($request);
        $active = filter_var($request->input('active'), FILTER_VALIDATE_BOOLEAN);
        $type = $request->input('type');
        $path = ApiRoutes::canonicalPath($request);

        // Server-to-server webhook: nobody is watching, and its responses must stay exactly as written.
        if (in_array($route, ['api.agora.notifications', 'api.sms.apitxt.delivery-reports'], true)) {
            return null;
        }

        if ($success && in_array($route, self::SILENT_ON_SUCCESS, true)) {
            return null;
        }

        // Every line is a catalogue key `<group>.toast.<action>.title|message`, in the language of the request.
        $text = static fn (string $action, string $part): string => (string) __($action.'.'.$part);
        $copy = static fn (string $action): array => [$text($action, 'title'), $text($action, 'message')];
        // Titles that carry the server's own (already localized) message, with the catalogue text as a fallback.
        $withBody = static fn (string $action): array => [$text($action, 'title'), (string) ($body['message'] ?? $text($action, 'message'))];

        [$title, $message] = match ($route) {
            'api.website.home.active-profiles.interest', 'api.website.home.active-girls.interest' => $active
                ? $copy('discovery.toast.interest_saved')
                : $copy('discovery.toast.interest_removed'),
            'api.website.home.active-profiles.like', 'api.website.home.active-girls.like' => $active
                ? $copy('discovery.toast.like_saved')
                : $copy('discovery.toast.like_removed'),
            'api.website.home.interaction' => self::interactionCopy((string) $type, $active, $copy),
            'api.website.home.presence' => filter_var($request->input('online'), FILTER_VALIDATE_BOOLEAN)
                ? $copy('home.toast.status_online')
                : $copy('home.toast.status_offline'),
            'api.website.home.profile.update' => $copy('profile.toast.updated'),
            'api.website.home.posts.store' => $copy('home.toast.post_shared'),
            'api.website.home.stories.store' => $copy('stories.toast.uploaded'),
            'api.website.home.stories.reaction' => $active
                ? $copy('stories.toast.reaction_added')
                : $copy('stories.toast.reaction_removed'),
            'api.website.home.stories.comments.store' => $copy('stories.toast.comment_posted'),
            'api.website.home.stories.replies.store' => $copy('stories.toast.reply_posted'),
            'api.website.home.stories.comments.destroy' => $copy('stories.toast.comment_deleted'),
            'api.website.home.stories.destroy' => $copy('stories.toast.deleted'),
            'api.website.home.stories.reports.store' => $withBody('stories.toast.report_submitted'),
            'api.website.home.profile.photo.store' => $withBody('profile.toast.photo_submitted'),
            'api.safety.reports.store' => $copy('safety.toast.report_submitted'),
            'api.safety.blocked.destroy' => $copy('safety.toast.member_unblocked'),
            'api.calls.store' => $copy('calls.toast.started'),
            'api.calls.accept' => $copy('calls.toast.accepted'),
            'api.calls.reject' => $copy('calls.toast.declined'),
            'api.calls.cancel' => $copy('calls.toast.cancelled'),
            'api.calls.end' => $copy('calls.toast.ended'),
            'api.calls.hide' => $copy('calls.toast.removed'),
            'api.calls.history.clear' => $copy('calls.toast.history_cleared'),
            'api.chat.extensions.store' => $copy('chat.toast.extended'),
            'api.wallet.orders.store' => $copy('wallet.toast.order_created'),
            'api.wallet.orders.verify' => $copy('wallet.toast.payment_verified'),
            'api.wallet.orders.failure' => $copy('wallet.toast.payment_failed'),
            'api.wallet.demo-purchases.store' => $copy('wallet.toast.demo_purchase_saved'),
            'api.host-plans.select' => $copy('host_plans.toast.selected'),
            'api.host.payout-account.store' => $copy('earnings.toast.payout_account_saved'),
            'api.host.withdrawals.store' => $copy('withdrawals.toast.requested'),
            'api.host.withdrawals.cancel' => $copy('withdrawals.toast.cancelled'),
            'api.website.spotlight.bookings.store' => $copy('spotlight.toast.booked'),
            'api.host-terms.accept' => $copy('host_verification.toast.terms_accepted'),
            'api.account.deletion' => $copy('settings.toast.deletion_requested'),
            'api.website.auth.register', 'api.customer.register' => $copy('auth.toast.account_created'),
            'api.customer.logout' => $copy('auth.toast.signed_out'),
            'api.website.auth.otp.request', 'api.website.auth.phone.link.request' => $withBody('auth.toast.code_requested'),
            'api.website.auth.otp.verify', 'api.website.auth.phone.link.verify' => $withBody('auth.toast.verified'),
            default => self::defaultCopy($request, $body, $success, $text),
        };

        if ($path === 'api/v1/auth/logout' || $path === 'api/v1/app/auth/logout') {
            [$title, $message] = [$text('auth.toast.signed_out', 'title'), (string) ($body['message'] ?? $text('auth.toast.signed_out', 'message'))];
        } elseif ($path === 'api/v1/notifications/read-all') {
            [$title, $message] = $copy('notifications.toast.read_all');
        } elseif (preg_match('/\Aapi\/v1\/notifications\/\d+\/read\z/', $path) === 1) {
            [$title, $message] = $copy('notifications.toast.read_one');
        } elseif ($path === 'api/v1/notification-preferences') {
            [$title, $message] = $copy('notifications.toast.preferences_saved');
        }

        if (! $success) {
            $title = $text('common.toast.needs_attention', 'title');
            $message = self::errorMessage($body, $text) ?? $message;
        }

        return ['type' => $success ? 'success' : 'warning', 'title' => $title, 'message' => $message];
    }

    /**
     * @param  callable(string): array{0:string,1:string}  $copy
     * @return array{0:string,1:string}
     */
    private static function interactionCopy(string $type, bool $active, callable $copy): array
    {
        return match ($type) {
            'block' => $active ? $copy('safety.toast.member_blocked') : $copy('safety.toast.member_unblocked'),
            'follow' => $active ? $copy('discovery.toast.follow_started') : $copy('discovery.toast.follow_ended'),
            'interest' => $active ? $copy('discovery.toast.interest_saved') : $copy('discovery.toast.interest_removed'),
            default => $active ? $copy('discovery.toast.like_saved') : $copy('discovery.toast.like_removed'),
        };
    }

    /**
     * Last resort for routes without explicit copy: build a human title from the route name instead of showing the
     * raw action ("Store", "Destroy"), e.g. api.host.payout-account.store becomes "Payout account saved". A title made
     * from a route name stays English (every member-facing route above has catalogue copy); only the nameless
     * fallback is a catalogue key.
     *
     * @param  callable(string, string): string  $text
     */
    private static function defaultTitle(string $route, callable $text): string
    {
        $segments = array_values(array_filter(explode('.', $route), static fn (string $segment): bool => $segment !== '' && $segment !== 'api'));
        $action = (string) array_pop($segments);
        if ($action === '') {
            return $text('common.toast.action_completed', 'title');
        }
        $noun = str((string) end($segments))->replace(['-', '_'], ' ')->singular()->lower()->toString();
        $label = static fn (string $text): string => ucfirst(trim($text));

        return match ($action) {
            'store' => $label($noun.' saved'),
            'update' => $label($noun.' updated'),
            'destroy' => $label($noun.' removed'),
            default => $label(str($action)->replace(['-', '_'], ' ')->lower()->toString().($noun !== '' ? ' '.$noun : '')),
        };
    }

    /**
     * @param  callable(string, string): string  $text
     * @return array{0:string,1:?string}
     */
    private static function defaultCopy(Request $request, array $body, bool $success, callable $text): array
    {
        $route = ApiRoutes::canonicalName($request);
        $title = $success ? self::defaultTitle($route, $text) : $text('common.toast.needs_attention', 'title');
        $message = is_string($body['message'] ?? null) && $body['message'] !== ''
            ? $body['message']
            : ($success ? $text('common.toast.saved', 'message') : null);

        return [$title, $message];
    }

    /** @param  callable(string, string): string  $text */
    private static function errorMessage(array $body, callable $text): ?string
    {
        if (is_string($body['message'] ?? null) && $body['message'] !== '') {
            return $body['message'];
        }

        foreach (($body['errors'] ?? []) as $messages) {
            if (is_array($messages) && is_string($messages[0] ?? null)) {
                return $messages[0];
            }
        }

        return $text('common.toast.not_completed', 'message');
    }
}
