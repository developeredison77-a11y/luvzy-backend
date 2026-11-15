<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;

final readonly class OtpLoginVerification
{
    public function __construct(
        public ?User $user,
        public ?string $registrationToken = null,
    ) {}
}
