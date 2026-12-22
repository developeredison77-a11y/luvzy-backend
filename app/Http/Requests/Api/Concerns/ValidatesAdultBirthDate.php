<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Concerns;

use Illuminate\Validation\Rule;

trait ValidatesAdultBirthDate
{
    /**
     * 18 to 110 years old, the same range the app checks before sending.
     *
     * @return array<int, mixed>
     */
    protected function adultBirthDateRules(bool $required = true): array
    {
        return [
            $required ? 'required' : 'nullable',
            'date',
            ...$this->birthDateBoundRules(),
        ];
    }

    /**
     * Bounds from today's date in India time (clients send the device's local date; the app timezone is UTC).
     * subYearsNoOverflow keeps 29 Feb from rolling into March.
     *
     * @return array<int, string>
     */
    private function birthDateBoundRules(): array
    {
        $today = now('Asia/Kolkata')->startOfDay();

        return [
            'before_or_equal:'.$today->copy()->subYearsNoOverflow(18)->toDateString(),
            'after:'.$today->copy()->subYearsNoOverflow(111)->toDateString(),
        ];
    }

    /** Registration: required unless config('auth.registration_requires_date_of_birth') is switched off. */
    protected function registrationBirthDateRules(): array
    {
        return [
            Rule::requiredIf((bool) config('auth.registration_requires_date_of_birth', true)),
            'nullable',
            'date',
            ...$this->birthDateBoundRules(),
        ];
    }

    /** @return array<string, string> */
    protected function adultBirthDateMessages(): array
    {
        return [
            'date_of_birth.required' => __('validation.dob.required'),
            'date_of_birth.before_or_equal' => __('validation.dob.min_age'),
            'date_of_birth.after' => __('validation.dob.year'),
        ];
    }
}
