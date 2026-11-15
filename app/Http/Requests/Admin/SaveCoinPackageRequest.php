<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveCoinPackageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('coin_packages.manage') ?? false;
    }

    public function rules(): array
    {
        $package = $this->route('package');

        return [
            'code' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('coin_packages', 'code')->ignore($package?->id)],
            'name' => ['required', 'string', 'max:120'],
            'coin_amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'bonus_coins' => ['required', 'integer', 'min:0', 'max:100000000'],
            'price_minor' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'is_active' => ['required', 'boolean'],
            'available_from' => ['nullable', 'date'],
            'available_until' => ['nullable', 'date', 'after_or_equal:available_from'],
            'display_order' => ['required', 'integer', 'min:0', 'max:65535', Rule::unique('coin_packages', 'display_order')->ignore($package?->id)],
            'promotional_label' => ['nullable', 'string', 'max:80'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'display_order.unique' => 'This display order is already assigned to another package.',
        ];
    }
}
