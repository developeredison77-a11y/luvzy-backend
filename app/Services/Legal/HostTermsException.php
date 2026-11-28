<?php

declare(strict_types=1);

namespace App\Services\Legal;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A Host Terms acceptance that cannot be recorded; renders as the contract's JSON error body. */
final class HostTermsException extends RuntimeException
{
    /** @param array<string, mixed> $extra additional top-level keys for the JSON body */
    private function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public static function notAHost(): self
    {
        return new self(403, 'host_terms_not_applicable', 'The Host Terms & Conditions apply to host accounts only.');
    }

    public static function outdated(string $currentVersion): self
    {
        return new self(409, 'host_terms_outdated', 'These Host Terms & Conditions have been updated. Please review the current version.', ['current_version' => $currentVersion]);
    }

    /** The English Host Terms text no longer matches config/legal.php, so nothing may be accepted until that is fixed. */
    public static function unavailable(): self
    {
        return new self(409, 'host_terms_unavailable', 'The Host Terms & Conditions are being updated and cannot be accepted right now. Please try again later.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode, ...$this->extra], $this->status);
    }

    /** An expected, user-facing outcome: not an application error to report. */
    public function report(): bool
    {
        return false;
    }
}
