<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

final class PurchaseChatExtensionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/', 'not_regex:/^auto-/i'], // "auto-" is reserved for automatic charges while sending
            // Only a confirmation of the price the member saw: the charge is always the plan's price on the server,
            // and a mismatch refuses the purchase (409) instead of charging a price they did not see.
            'expected_coins' => ['sometimes', 'integer', 'min:0', 'max:1000000000'],
            'coins' => ['prohibited'],
            'messages' => ['prohibited'],
            'price' => ['prohibited'],
        ];
    }
}
