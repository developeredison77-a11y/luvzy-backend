<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

final class StoreHostWithdrawalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount' => ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,11})(\.[0-9]{1,2})?$/'],
            'payout_account_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:100', 'regex:/^[A-Za-z0-9._:-]+$/'],
            // The fee the client showed her (from eligibility). Only compared with the server's rates, never used to calculate.
            'expected_service_fee_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'expected_handling_charge' => ['nullable', 'string', 'regex:/^(0|[1-9][0-9]{0,11})(\.[0-9]{1,2})?$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'amount.required' => __('earnings.withdrawal_validation.amount_required'),
            'amount.regex' => __('earnings.withdrawal_validation.amount_format'),
        ];
    }
}
