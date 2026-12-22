<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateWithdrawalStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('withdrawals.review') ?? false;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:approved,rejected'],
            'reason' => ['required', 'string', 'max:1000'],
            // Optional note shown to the host; only a rejection can carry one.
            'host_message' => ['exclude_unless:status,rejected', 'nullable', 'string', 'max:500'],
            // Approval only: confirm the funding-risk warnings and the payout-account change shown on the review page.
            'acknowledge_funding_risk' => ['sometimes', 'boolean'],
            'acknowledge_payout_mismatch' => ['sometimes', 'boolean'],
            // The warnings the administrator saw (hash from the review page); the service refuses an acknowledgement of other warnings.
            'seen_funding_flags' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }
}
