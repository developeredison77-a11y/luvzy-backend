<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use RuntimeException;

/** The evaluation cannot tell which payment mode counts yet (gateway not configured outside production): retry later, change nothing. */
final class ReferralEvaluationDeferred extends RuntimeException {}
