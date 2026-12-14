<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls\Concerns;

use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Shared by the three gift bodies: gifts are picked from the catalog, a `coins` key is a legacy app and is refused. */
trait GiftRequestRules
{
    /** @return array<string, list<mixed>> */
    private function legacyCoinsRule(): array
    {
        return ['coins' => ['prohibited']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['coins.prohibited' => __('errors.calls.gift_catalog_required')];
    }

    /** An old app sending `coins` gets exactly the update message, whatever else it got wrong. */
    protected function failedValidation(Validator $validator): void
    {
        if ($validator->errors()->has('coins')) {
            $message = __('errors.calls.gift_catalog_required');

            throw new HttpResponseException(response()->json(['message' => $message, 'errors' => ['coins' => [$message]]], 422));
        }

        parent::failedValidation($validator);
    }

    /** Only a JSON integer: "5", 5.0 and 5.5 are refused, so a string or float never reaches the gift rules. */
    private static function wholeNumber(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value)) {
                $fail(__('validation.integer', ['attribute' => $attribute]));
            }
        };
    }
}
