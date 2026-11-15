<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Auth;

use App\Http\Requests\Api\Concerns\ValidatesIndianPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

final class RegisterCustomerRequest extends FormRequest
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
            'registration_token' => ['required', 'string', 'regex:/^\d{10}[A-Za-z0-9]{16}$/'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'latitude' => ['nullable', 'required_with:longitude,location_accuracy_m', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude,location_accuracy_m', 'numeric', 'between:-180,180'],
            'location_accuracy_m' => ['nullable', 'required_with:latitude,longitude', 'numeric', 'between:0,100000'],
            'account_type' => ['required', 'in:boy,girl'],
            'notifications_enabled' => ['sometimes', 'boolean'],
            'adult_consent' => ['accepted'],
        ];
    }
}
