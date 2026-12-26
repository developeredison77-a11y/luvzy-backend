<?php

declare(strict_types=1);

namespace App\Services\Calls;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A call request that cannot proceed; renders as the contract's JSON error body. */
final class CallException extends RuntimeException
{
    /** Internal marker for the caller already being in a call (never rendered; logic must not match on message text). */
    public const REASON_CALLER_BUSY = 'caller_busy';

    /**
     * @param  array<string,mixed>  $extra  additional top-level keys for the JSON body
     * @param  string|null  $reason  internal marker for server-side branching; not part of the response
     */
    public function __construct(public readonly int $status, string $message, public readonly array $extra = [], public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self(503, __('errors.calls.not_configured'));
    }

    /** Same body as a missing id (`Not found.`), so a member cannot tell "not yours" from "does not exist". */
    public static function notFound(?string $message = null): self
    {
        return new self(404, $message ?? __('errors.generic.not_found'));
    }

    /** Same body as the member middleware's Host Terms lock. */
    public static function hostTermsRequired(): self
    {
        return new self(403, __('errors.host_terms.required'), ['code' => 'host_terms_required']);
    }

    public static function forbidden(string $message): self
    {
        return new self(403, $message);
    }

    public static function conflict(string $message): self
    {
        return new self(409, $message);
    }

    public static function callerBusy(): self
    {
        return new self(409, __('errors.calls.caller_busy'), reason: self::REASON_CALLER_BUSY);
    }

    public static function insufficientCoins(int $required, int $balance): self
    {
        $message = __('errors.calls.not_enough_coins', ['required' => $required, 'balance' => $balance]);

        return new self(422, $message, ['errors' => ['coins' => [$message]], 'required_coins' => $required, 'balance' => $balance]);
    }

    /** Random match found no eligible host. `exhausted` is true when eligible hosts exist but all were already shown to this caller. */
    public static function noHostsAvailable(bool $exhausted): self
    {
        return new self(409, __('errors.calls.no_hosts_available'), ['code' => 'no_hosts_available', 'exhausted' => $exhausted]);
    }

    /** The host the client matched is no longer eligible; the client shuffles again. */
    public static function matchedHostUnavailable(): self
    {
        return new self(409, __('errors.calls.matched_host_unavailable'), ['code' => 'matched_host_unavailable']);
    }

    /** Coin spending is paused on the caller's account, so no billable call can start. */
    public static function spendingPaused(): self
    {
        return new self(409, __('errors.wallet.spending_paused'), ['code' => 'spending_paused']);
    }

    /** The call cannot take gifts: not ongoing, not billable, or no earnings snapshot. */
    public static function giftUnavailable(): self
    {
        return new self(409, __('errors.calls.gift_unavailable'));
    }

    public static function giftOnlyCaller(): self
    {
        return new self(403, __('errors.calls.gift_only_caller'));
    }

    public static function giftRequestOnlyHost(): self
    {
        return new self(403, __('errors.calls.gift_request_only_host'));
    }

    /** The gift is unknown or no longer active in the catalog. */
    public static function giftUnknown(): self
    {
        $message = __('errors.calls.gift_unknown');

        return new self(422, $message, ['code' => 'gift_unknown', 'errors' => ['gift_id' => [$message]]]);
    }

    /** The price the app showed differs from the catalog's current price; nothing was charged. @param array{id:int,name:string,image_url:?string,coin_price:int} $gift */
    public static function giftPriceChanged(array $gift): self
    {
        return new self(409, __('errors.calls.gift_price_changed'), ['code' => 'gift_price_changed', 'gift' => $gift]);
    }

    /** The caller cannot afford the gift while keeping the reserve. `$maxSendable` is the most he could spend now. */
    public static function giftNotEnoughCoins(int $balance, int $reserve, int $maxSendable): self
    {
        $message = __('errors.calls.gift_not_enough_coins', ['reserve' => $reserve]);

        return new self(422, $message, [
            'code' => 'gift_not_enough_coins',
            'errors' => ['gift_id' => [$message]],
            'balance' => $balance,
            'reserve_coins' => $reserve,
            'max_sendable' => max(0, $maxSendable),
        ]);
    }

    /** The call already carries the most gifts one call may have. */
    public static function giftCallLimitReached(int $max, int $sent): self
    {
        $message = __('errors.calls.gift_call_limit_reached', ['max' => $max]);

        return new self(422, $message, [
            'code' => 'gift_call_limit_reached',
            'errors' => ['gift_id' => [$message]],
            'limit' => 'call_cap',
            'max_gifts' => $max,
            'gifts_sent' => $sent,
        ]);
    }

    public static function giftRequestPending(): self
    {
        return new self(409, __('errors.calls.gift_request_pending'));
    }

    public static function giftRequestClosed(): self
    {
        return new self(409, __('errors.calls.gift_request_closed'));
    }

    /** The request is younger than the accept guard (a host cannot swap the amount just as the caller taps Accept). */
    public static function giftRequestTooNew(): self
    {
        return new self(409, __('errors.calls.gift_request_too_new'));
    }

    public static function giftRequestCooldown(int $retryAfterSeconds): self
    {
        return new self(429, __('errors.calls.gift_request_cooldown'), ['retry_after_seconds' => $retryAfterSeconds]);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()] + $this->extra, $this->status);
    }
}
