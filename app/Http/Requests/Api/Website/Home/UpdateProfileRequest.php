<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateProfileRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('city'))) {
            $city = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $this->input('city'));
            $this->merge(['city' => $city ?? '']);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            // 18 to 110 years old, the same range the app checks before sending.
            'date_of_birth' => ['required', 'date', 'before_or_equal:'.now()->subYears(18)->toDateString(), 'after:'.now()->subYears(111)->toDateString()],
            'city' => ['required', 'string', 'min:2', 'max:120', 'regex:/\pL/u', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'bio' => ['nullable', 'string', 'max:500'],
            'occupation' => ['nullable', 'string', 'max:160'],
            'interests' => ['sometimes', 'array', 'max:20'],
            'interests.*' => ['string', 'min:1', 'max:40'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'date_of_birth.required' => __('validation.dob.required'),
            'date_of_birth.before_or_equal' => __('validation.dob.min_age'),
            'date_of_birth.after' => __('validation.dob.year'),
            'city.regex' => __('validation.city.letters'),
        ];
    }
}
