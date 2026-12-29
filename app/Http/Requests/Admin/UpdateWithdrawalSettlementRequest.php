<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateWithdrawalSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('withdrawals.execute') ?? false;
    }

    /** "utr 123-456" and "UTR123456" are the same bank reference: store and compare one canonical form. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('settlement_reference'))) {
            $this->merge(['settlement_reference' => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $this->input('settlement_reference')))]);
        }
    }

    public function messages(): array
    {
        return ['payment_proof_id.required' => 'Upload the payment proof before marking this payout paid.'];
    }

    public function rules(): array
    {
        return [
            // completed = the transfer was made; failed = it bounced and the held amount returns to the host.
            'status' => ['required', 'in:completed,failed'],
            'settlement_reference' => ['nullable', 'required_if:status,completed', 'string', 'min:4', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\\-\\/ ]*$/'],
            'reason' => ['required', 'string', 'max:1000'],
            // A paid payout needs one of the proofs uploaded to this withdrawal; the service checks that under lock.
            'payment_proof_id' => ['exclude_unless:status,completed', 'required', 'integer'],
            // Optional note shown to the host; only a failed payout can carry one.
            'host_message' => ['exclude_unless:status,failed', 'nullable', 'string', 'max:500'],
            // Required in practice only while the host is age-locked; the service enforces it under lock.
            'acknowledge_age_hold' => ['exclude_unless:status,completed', 'nullable', 'boolean'],
            // Required in practice only while the host's earnings are on hold; the service enforces it under lock.
            'acknowledge_earnings_hold' => ['exclude_unless:status,completed', 'nullable', 'boolean'],
            // Referral-held earnings: the amount (paise) the admin saw; the service enforces both under lock.
            'acknowledge_referral_hold' => ['exclude_unless:status,completed', 'nullable', 'boolean'],
            'expected_referral_held_minor' => ['exclude_unless:status,completed', 'nullable', 'integer', 'min:0'],
            // Hash of the active hold ids the admin saw: the same amount from another hold set is a different review.
            'expected_referral_hold_ids_hash' => ['exclude_unless:status,completed', 'nullable', 'string', 'max:64'],
            // The hold time the admin saw when confirming; it must still be the current hold.
            'expected_earnings_held_at' => ['exclude_unless:status,completed', 'nullable', 'string', 'max:40'],
        ];
    }
}
