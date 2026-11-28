<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class RefundCoinPurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ($this->user('admin')?->hasPermission('payments.view') ?? false)
            && ($this->user('admin')?->hasPermission('payments.refund') ?? false);
    }

    public function rules(): array
    {
        return [
            // Integer minor units (paise). The upper bound is enforced against the live remaining amount in the service.
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
