<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateWithdrawalSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('withdrawals.approve') ?? false;
    }

    /** "utr 123-456" and "UTR123456" are the same bank reference: store and compare one canonical form. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('settlement_reference'))) {
            $this->merge(['settlement_reference' => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $this->input('settlement_reference')))]);
        }
    }

    public function rules(): array
    {
        return [
            // completed = the transfer was made; failed = it bounced and the held amount returns to the host.
            'status' => ['required', 'in:completed,failed'],
            'settlement_reference' => ['nullable', 'required_if:status,completed', 'string', 'min:4', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\\-\\/ ]*$/'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
