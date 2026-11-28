<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Put a host's earnings on hold, or release a hold placed after a refund / chargeback, with a recorded reason. */
final class UpdateUserEarningsHoldRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('withdrawals.approve') ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'earnings_held' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
