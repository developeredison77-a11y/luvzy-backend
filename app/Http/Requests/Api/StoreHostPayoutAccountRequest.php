<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

final class StoreHostPayoutAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'account_holder_name' => ['required', 'string', 'max:120'],
            'bank_name' => ['required', 'string', 'max:120'],
            'account_number' => ['required', 'string', 'regex:/^[0-9]{9,18}$/'],
            'ifsc_code' => ['required', 'string', 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'account_holder_name.required' => __('earnings.payout_validation.holder_required'),
            'bank_name.required' => __('earnings.payout_validation.bank_required'),
            'account_number.required' => __('earnings.payout_validation.number_required'),
            'account_number.regex' => __('earnings.payout_validation.number_format'),
            'ifsc_code.required' => __('earnings.payout_validation.ifsc_required'),
            'ifsc_code.regex' => __('earnings.payout_validation.ifsc_format'),
        ];
    }
}
