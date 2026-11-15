<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Auth;

use App\Http\Requests\Api\Concerns\ValidatesIndianPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

final class RequestPhoneLinkOtpRequest extends FormRequest
{
    use ValidatesIndianPhoneNumber;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'phone' => $this->indianPhoneNumberRules(),
        ];
    }
}
