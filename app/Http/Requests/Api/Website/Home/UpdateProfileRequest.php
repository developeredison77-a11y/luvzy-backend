<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use App\Http\Requests\Api\Concerns\ValidatesAdultBirthDate;
use App\Rules\SafeMemberText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateProfileRequest extends FormRequest
{
    use ValidatesAdultBirthDate;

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
        // Text already saved is not checked again, so an older value never blocks an unrelated change.
        $profile = $this->user()?->profile;
        $savedInterests = (array) ($profile?->interests ?? []);
        $changed = fn (string $field): array => $this->input($field) === $profile?->getAttribute($field) ? [] : [new SafeMemberText];

        return [
            'date_of_birth' => $this->adultBirthDateRules(),
            'city' => ['required', 'string', 'min:2', 'max:120', 'regex:/\pL/u', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'bio' => ['nullable', 'string', 'max:500', ...$changed('bio')],
            'occupation' => ['nullable', 'string', 'max:160', ...$changed('occupation')],
            'interests' => ['sometimes', 'array', 'max:20'],
            'interests.*' => Rule::forEach(static fn (mixed $value): array => [
                'string', 'min:1', 'max:40', ...(in_array($value, $savedInterests, true) ? [] : [new SafeMemberText]),
            ]),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->adultBirthDateMessages() + [
            'city.regex' => __('validation.city.letters'),
        ];
    }
}
