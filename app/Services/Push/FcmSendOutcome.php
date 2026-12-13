<?php

declare(strict_types=1);

namespace App\Services\Push;

/** What one FCM send produced. `messageName` is set only on 2xx; `errorCode` is a short code, never a message or token. */
final class FcmSendOutcome
{
    public function __construct(
        public readonly FcmResult $result,
        public readonly ?string $messageName = null,
        public readonly ?string $errorCode = null,
    ) {}
}
