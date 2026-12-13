<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Resolve a payment alert or discrepancy: a note is required. */
final class ResolvePaymentReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ($this->user('admin')?->hasPermission('payments.view') ?? false)
            && ($this->user('admin')?->hasPermission('payments.reconcile') ?? false);
    }

    public function rules(): array
    {
        // Any non-empty note (owner decision 2026-12-13: no minimum length).
        return ['note' => ['required', 'string', 'max:1000']];
    }
}
