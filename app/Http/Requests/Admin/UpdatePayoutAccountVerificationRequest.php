<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdatePayoutAccountVerificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('withdrawals.approve') ?? false;
    }

    public function rules(): array
    {
        return [
            // verified = bank details were checked and may receive payouts; pending = verification withdrawn.
            'verification_status' => ['required', 'in:verified,pending'],
            // The account state the admin reviewed (its updated_at); a later change by the host is refused.
            'expected_updated_at' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
