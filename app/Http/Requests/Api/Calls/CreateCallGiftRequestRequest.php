<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls;

use Illuminate\Foundation\Http\FormRequest;

final class CreateCallGiftRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return ['coins' => ['required', 'integer', 'min:1', 'max:1000000', self::wholeNumber()]];
    }

    /** Only a JSON integer: "50", 50.0 and 50.5 are refused, so a string or float never reaches the gift rules. */
    private static function wholeNumber(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_int($value)) {
                $fail(__('validation.integer', ['attribute' => $attribute]));
            }
        };
    }
}
