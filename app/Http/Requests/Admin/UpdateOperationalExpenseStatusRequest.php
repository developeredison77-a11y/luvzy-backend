<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateOperationalExpenseStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('coin_revenue.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'payment_status' => ['required', 'in:planned,paid,cancelled'],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ];
    }
}
