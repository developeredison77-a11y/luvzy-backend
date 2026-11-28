<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Wallet;

use Illuminate\Foundation\Http\FormRequest;

final class VerifyWalletOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'razorpay_order_id' => ['required', 'string', 'max:64', 'regex:/^order_[A-Za-z0-9]+$/'],
            'razorpay_payment_id' => ['required', 'string', 'max:64', 'regex:/^pay_[A-Za-z0-9]+$/'],
            'razorpay_signature' => ['required', 'string', 'max:128', 'regex:/^[A-Fa-f0-9]+$/'],
        ];
    }
}
