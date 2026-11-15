<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Auth;

use App\Http\Requests\Api\Concerns\ValidatesIndianPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

final class VerifyPhoneLinkOtpRequest extends FormRequest
{
    use ValidatesIndianPhoneNumber;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone' => $this->indianPhoneNumberRules(),
            'challenge_id' => ['required', 'uuid'],
            'otp' => ['required', 'string', 'regex:/^\d{6}$/'],
        ];
    }
}
