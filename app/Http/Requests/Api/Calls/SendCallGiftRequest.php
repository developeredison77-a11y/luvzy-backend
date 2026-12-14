<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Calls;

use App\Http\Requests\Api\Calls\Concerns\GiftRequestRules;
use Illuminate\Foundation\Http\FormRequest;

final class SendCallGiftRequest extends FormRequest
{
    use GiftRequestRules;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return $this->legacyCoinsRule() + [
            'gift_id' => ['required', 'integer', 'min:1', self::wholeNumber()],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/', 'not_regex:/^auto-/i'],
            // The price the app showed; a mismatch is 409 gift_price_changed. The server never charges it.
            'expected_coins' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000', self::wholeNumber()],
        ];
    }
}
