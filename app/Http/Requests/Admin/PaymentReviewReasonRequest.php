<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Lift a payment restriction or repair a discrepancy: a reason is required. */
final class PaymentReviewReasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ($this->user('admin')?->hasPermission('payments.view') ?? false)
            && ($this->user('admin')?->hasPermission('payments.reconcile') ?? false);
    }

    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:10', 'max:1000']];
    }
}
