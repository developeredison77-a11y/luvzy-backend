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

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()] + $this->extra, $this->status);
    }
}
