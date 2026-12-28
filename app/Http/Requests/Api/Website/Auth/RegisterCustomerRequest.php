<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Auth;

use App\Http\Requests\Api\Concerns\ValidatesAdultBirthDate;
use App\Http\Requests\Api\Concerns\ValidatesIndianPhoneNumber;
use App\Models\UserProfile;
use App\Rules\SafeMemberText;
use Illuminate\Foundation\Http\FormRequest;

final class RegisterCustomerRequest extends FormRequest
{
    use ValidatesAdultBirthDate;
    use ValidatesIndianPhoneNumber {
        messages as phoneMessages;
    }

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $city = $this->input('city');
        if (is_string($city)) {
            // Unicode-trim; a blank city becomes null so registration saves the default city.
            $this->merge(['city' => UserProfile::normalizeCity($city)]);
        }
    }

    public function rules(): array
    {
        return [
            'city' => ['sometimes', 'nullable', 'string', 'max:120', 'min:2', 'regex:/\pL/u', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'phone' => $this->indianPhoneNumberRules(),
            'challenge_id' => ['required', 'uuid'],
            'registration_token' => ['required', 'string', 'regex:/^\d{10}[A-Za-z0-9]{16}$/'],
            'name' => ['required', 'string', 'min:2', 'max:120', 'regex:/^\pL[\pL\pM .\'-]*$/u', new SafeMemberText],
            'account_type' => ['required', 'in:boy,girl'],
            'notifications_enabled' => ['sometimes', 'boolean'],
            'date_of_birth' => $this->registrationBirthDateRules(),
            'adult_consent' => ['accepted'],
            // Terms of Service and Community Guidelines: recorded at sign-up only when the member ticked them.
            'terms_accepted' => ['sometimes', 'boolean', 'accepted'],
            // Loose on purpose: a badly formed code gets the same generic error as an unknown one.
            'referral_code' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->phoneMessages() + $this->adultBirthDateMessages() + [
            'name.required' => __('validation.name.required'),
            'name.min' => __('validation.name.min'),
            'name.regex' => __('validation.name.characters'),
            'city.regex' => __('validation.city.letters'),
        ];
    }
}
