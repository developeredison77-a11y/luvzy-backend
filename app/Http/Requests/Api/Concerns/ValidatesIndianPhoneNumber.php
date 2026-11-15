<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Concerns;

trait ValidatesIndianPhoneNumber
{
    /** @return array<int, string> */
    protected function indianPhoneNumberRules(): array
    {
        return ['required', 'string', 'regex:/^\+91[6-9]\d{9}$/'];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $digits = preg_replace('/\D+/', '', (string) $this->input('phone', '')) ?? '';
        $nationalNumber = strlen($digits) === 12 && str_starts_with($digits, '91')
            ? substr($digits, 2)
            : $digits;

        $message = preg_match('/^[0-5]\d{9}$/', $nationalNumber)
            ? 'Enter a number starting with 6, 7, 8, or 9.'
            : 'Enter a valid mobile number.';

        return ['phone.regex' => $message];
    }
}
