<?php

declare(strict_types=1);

namespace App\Services\Push;

enum FcmResult: string
{
    case Sent = 'sent';
    /** The target id is gone or invalid: delete the device row. */
    case Unregistered = 'unregistered';
    /** Throttled or a server error: try again later. */
    case Retryable = 'retryable';
    case Failed = 'failed';
}
