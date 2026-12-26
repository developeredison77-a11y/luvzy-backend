<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay;

use RuntimeException;

/**
 * A failed Google Play Developer API call. Carries only the HTTP status (null when no response), Google's error.status
 * string and a short code. Never holds a purchase token, request or response body, or credentials.
 */
final class GooglePlayApiException extends RuntimeException
{
    public function __construct(
        public readonly ?int $httpStatus,
        public readonly string $googleStatus,
        public readonly string $errorCode,
    ) {
        parent::__construct('Google Play API call failed ('.$errorCode.').', $httpStatus ?? 0);
    }

    public function isNotFound(): bool
    {
        return $this->httpStatus === 404;
    }

    /** 400, 404 or 410: Google has no such purchase or token (a real "not found", not a configuration problem). */
    public function isDefinitiveNotFound(): bool
    {
        return in_array($this->httpStatus, [400, 404, 410], true);
    }

    /** 401 or 403: our credentials or the service account permissions are wrong. Not a purchase problem. */
    public function isAuthFailure(): bool
    {
        return $this->httpStatus === 401 || $this->httpStatus === 403;
    }

    public function isConflict(): bool
    {
        return $this->httpStatus === 409;
    }

    /** Network failure, timeout, 429 or 5xx: worth retrying later. */
    public function isRetryable(): bool
    {
        return $this->httpStatus === null || $this->httpStatus === 429 || $this->httpStatus >= 500 || $this->httpStatus === 401;
    }
}
