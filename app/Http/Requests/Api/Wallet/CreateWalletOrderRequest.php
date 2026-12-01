<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Wallet;

use Illuminate\Foundation\Http\FormRequest;

final class CreateWalletOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'package_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            // Google Play alternative billing token from the Android app; rejected for the website in the controller.
            'external_transaction_token' => ['nullable', 'string', 'max:2048'],
            'amount' => ['prohibited'],
            'coins' => ['prohibited'],
            'price' => ['prohibited'],
        ];
    }
}
