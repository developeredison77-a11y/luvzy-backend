<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\App\Auth;

use App\Http\Requests\Api\Concerns\ValidatesIndianPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

final class RegisterCustomerRequest extends FormRequest
{
    use ValidatesIndianPhoneNumber {
        messages as phoneMessages;
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone' => $this->indianPhoneNumberRules(),
            'challenge_id' => ['required', 'uuid'],
            'registration_token' => ['required', 'string', 'regex:/^\d{10}[A-Za-z0-9]{16}$/'],
            'name' => ['required', 'string', 'min:2', 'max:120', 'regex:/^\pL[\pL\pM .\'-]*$/u'],
            'city' => ['required', 'string', 'min:2', 'max:120', 'regex:/\pL/u', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'account_type' => ['required', 'in:boy,girl'],
            'notifications_enabled' => ['sometimes', 'boolean'],
            'adult_consent' => ['accepted'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->phoneMessages() + [
            'name.required' => __('validation.name.required'),
            'name.min' => __('validation.name.min'),
            'name.regex' => __('validation.name.characters'),
            'city.regex' => __('validation.city.letters'),
        ];
    }
}
