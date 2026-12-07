<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Auth;

use App\Http\Requests\Api\Concerns\ValidatesIndianPhoneNumber;
use App\Models\UserProfile;
use Illuminate\Foundation\Http\FormRequest;

final class RegisterCustomerRequest extends FormRequest
{
    use ValidatesIndianPhoneNumber;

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
            'city' => ['sometimes', 'nullable', 'string', 'max:120', 'min:2', 'regex:/[\pL\pN]/u', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'phone' => $this->indianPhoneNumberRules(),
            'challenge_id' => ['required', 'uuid'],
            'registration_token' => ['required', 'string', 'regex:/^\d{10}[A-Za-z0-9]{16}$/'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'account_type' => ['required', 'in:boy,girl'],
            'notifications_enabled' => ['sometimes', 'boolean'],
            'adult_consent' => ['accepted'],
        ];
    }
}
