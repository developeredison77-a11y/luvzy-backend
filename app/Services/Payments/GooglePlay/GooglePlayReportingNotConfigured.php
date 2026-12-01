<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay;

use RuntimeException;

final class GooglePlayReportingNotConfigured extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'Google Play external transaction reporting is not available: it needs alternative billing enrolment '
            .'(GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED), a package name, a service account, and an approved tax split policy.'
        );
    }
}
