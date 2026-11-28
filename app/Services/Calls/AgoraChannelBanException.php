<?php

declare(strict_types=1);

namespace App\Services\Calls;

use RuntimeException;

/** Agora refused or could not process a channel ban. Carries only the HTTP status and a truncated Agora message. */
final class AgoraChannelBanException extends RuntimeException
{
    public function __construct(
        public readonly ?int $status,
        public readonly bool $retryable,
        public readonly string $agoraMessage = '',
    ) {
        parent::__construct($status === null
            ? 'Agora channel ban failed: no response.'
            : "Agora channel ban failed with HTTP {$status}.");
    }
}
