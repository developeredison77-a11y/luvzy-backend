<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class PreviewCoinRevenueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('coin_revenue.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'interaction_type' => ['required', 'in:chat,audio,video'],
            'plan_id' => ['required', 'integer', 'exists:host_call_plans,id'],
            'coins' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'units' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'allocated_overhead_minor' => ['sometimes', 'integer', 'min:0', 'max:1000000000000'],
        ];
    }
}
