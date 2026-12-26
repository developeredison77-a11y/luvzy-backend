<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Wallet;

use Illuminate\Foundation\Http\FormRequest;

final class VerifyPlayPurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'purchase_token' => ['required', 'string', 'max:1024', 'regex:/^[A-Za-z0-9_][A-Za-z0-9._:-]{19,1023}$/'],
            'product_id' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9._]{0,139}$/'],
            'amount' => ['prohibited'],
            'coins' => ['prohibited'],
            'price' => ['prohibited'],
        ];
    }
}
