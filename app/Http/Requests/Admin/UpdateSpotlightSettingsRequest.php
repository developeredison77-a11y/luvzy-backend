<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateSpotlightSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('spotlight.settings.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'], 'visible' => ['required', 'boolean'],
            'pricing.one_day' => ['required', 'integer', 'min:1', 'max:100000000'],
            'pricing.three_day' => ['required', 'integer', 'min:1', 'max:100000000'],
            'pricing.seven_day' => ['required', 'integer', 'min:1', 'max:100000000'],
            'pricing.custom_per_day' => ['required', 'integer', 'min:1', 'max:100000000'],
            'minimum_days' => ['required', 'integer', 'min:1', 'max:30'],
            'maximum_days' => ['required', 'integer', 'gte:minimum_days', 'max:30'],
            'advance_days' => ['required', 'integer', 'min:1', 'max:365'],
            'timezone' => ['required', 'timezone'],
            'cancellation_policy' => ['required', 'string', 'min:10', 'max:500'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }
}
