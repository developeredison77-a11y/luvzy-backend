<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Support;

final class ProviderNotConfigured extends ProviderSyncException
{
    public function __construct(string $safeMessage = 'The provider credentials are not configured.')
    {
        parent::__construct('not_configured', $safeMessage, false);
    }
}
