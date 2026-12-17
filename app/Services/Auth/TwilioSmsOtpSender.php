<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Support\Facades\Http;
use Throwable;

final class TwilioSmsOtpSender implements SmsOtpSender
{
    public function assertConfigured(): void
    {
        $sid = (string) config('services.twilio.account_sid');
        $token = (string) config('services.twilio.auth_token');
        $from = (string) config('services.twilio.from');

        if (! preg_match('/^AC[a-fA-F0-9]{32}$/', $sid) || $token === '' || $from === '') {
            throw new SmsOtpNotConfigured('SMS delivery is not configured.');
        }
    }

    public function send(string $phone, string $code): SmsSendReceipt
    {
        $this->assertConfigured();
        $sid = (string) config('services.twilio.account_sid');
        $token = (string) config('services.twilio.auth_token');
        $from = (string) config('services.twilio.from');

        try {
            $response = Http::asForm()
                ->withBasicAuth($sid, $token)
                ->timeout(8)
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", [
                    'From' => $from,
                    'To' => $phone,
                    'Body' => __('sms.otp.sign_in', ['code' => $code], 'en'),
                ]);

            if (! $response->successful()) {
                throw new SmsOtpDeliveryFailed('SMS provider rejected the delivery request.', receipt: new SmsSendReceipt('twilio', httpStatus: $response->status()));
            }
        } catch (SmsOtpDeliveryFailed $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new SmsOtpDeliveryFailed('SMS provider could not complete the delivery request.', previous: $exception, receipt: SmsSendReceipt::none('twilio'));
        }

        return SmsSendReceipt::none('twilio');
    }
}
