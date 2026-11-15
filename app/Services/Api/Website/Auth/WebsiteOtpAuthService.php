<?php

declare(strict_types=1);

namespace App\Services\Api\Website\Auth;

use App\Models\User;
use App\Services\Auth\OtpChallengeService;
use App\Services\Auth\OtpLoginVerification;

final class WebsiteOtpAuthService
{
    public function __construct(private readonly OtpChallengeService $otp) {}

    public function demoOtpEnabled(): bool
    {
        return $this->otp->demoOtpEnabled();
    }

    public function requestLoginOtp(string $phone): string
    {
        return $this->otp->requestLoginOtp($phone, 'website');
    }

    public function requestPhoneLinkOtp(string $email, string $password, string $phone): string
    {
        return $this->otp->requestPhoneLinkOtp($email, $password, $phone, 'website');
    }

    public function verifyLoginOtp(string $phone, string $challengeId, string $code): OtpLoginVerification
    {
        return $this->otp->verifyLoginOtp($phone, $challengeId, $code, 'website');
    }

    public function verifyPhoneLinkOtp(string $phone, string $challengeId, string $code): User
    {
        return $this->otp->verifyPhoneLinkOtp($phone, $challengeId, $code, 'website');
    }
}
