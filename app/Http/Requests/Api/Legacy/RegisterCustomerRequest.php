<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Legacy;

use App\Http\Requests\Api\Concerns\ValidatesAdultBirthDate;
use App\Rules\SafeMemberText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class RegisterCustomerRequest extends FormRequest
{
    use ValidatesAdultBirthDate;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120', new SafeMemberText],
            'email' => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
            'password' => ['required', Password::min(10)->letters()->numbers()],
            'password_confirmation' => ['required', 'same:password'],
            'date_of_birth' => $this->adultBirthDateRules(),
            'city' => ['required', 'string', 'min:2', 'max:120'],
            'account_type' => ['required', 'in:boy,girl'],
            'notifications_enabled' => ['sometimes', 'boolean'],
            'adult_consent' => ['accepted'],
            // Terms of Service and Community Guidelines: recorded at sign-up only when the member ticked them.
            'terms_accepted' => ['sometimes', 'boolean', 'accepted'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->adultBirthDateMessages();
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }
}
