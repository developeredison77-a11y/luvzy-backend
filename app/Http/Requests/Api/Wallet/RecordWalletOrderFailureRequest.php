<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Wallet;

use Illuminate\Foundation\Http\FormRequest;

final class RecordWalletOrderFailureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'in:cancelled,failed'],
            'code' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:500'],
            'razorpay_payment_id' => ['nullable', 'string', 'max:64', 'regex:/^pay_[A-Za-z0-9]+$/'],
        ];
    }
}
