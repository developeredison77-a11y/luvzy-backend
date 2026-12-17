<?php

declare(strict_types=1);

namespace App\Services\Auth;

/** Delivers a one-time code by SMS. The code is generated and verified by Laravel, never by the provider. */
interface SmsOtpSender
{
    /** @throws SmsOtpNotConfigured */
    public function assertConfigured(): void;

    /** @throws SmsOtpNotConfigured|SmsOtpDeliveryFailed */
    public function send(string $phone, string $code): SmsSendReceipt;
}
