<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay\Contracts;

/** Supplies the OAuth2 bearer for the Google Play Developer API. */
interface PlayAccessTokenProvider
{
    public function token(): string;

    /** Drop any cached token (after a 401), so the next call fetches a fresh one. */
    public function forget(): void;
}
