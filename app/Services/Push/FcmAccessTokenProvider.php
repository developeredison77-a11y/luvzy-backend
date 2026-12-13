<?php

declare(strict_types=1);

namespace App\Services\Push;

/** Supplies the OAuth2 bearer for FCM HTTP v1. */
interface FcmAccessTokenProvider
{
    public function token(): string;

    /** Drop any cached token (after a 401), so the next call fetches a fresh one. */
    public function forget(): void;
}
