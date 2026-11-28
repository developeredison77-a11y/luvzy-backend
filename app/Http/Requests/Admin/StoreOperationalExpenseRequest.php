<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class StoreOperationalExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('coin_revenue.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'idempotency_key' => ['required', 'uuid'],
            'category' => ['required', 'in:server,reverb,email,sms,storage,marketing,salaries,other'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'recurrence' => ['required', 'in:one_time,daily,weekly,monthly,quarterly,yearly'],
            'period_start' => ['required', 'date'],
            'period_end' => ['nullable', 'date', 'after_or_equal:period_start'],
            'description' => ['nullable', 'string', 'max:2000'],
            'payment_status' => ['required', 'in:planned,paid,cancelled'],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ];
    }
}
