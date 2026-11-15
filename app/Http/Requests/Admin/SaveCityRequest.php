<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\City;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveCityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('cities.manage') ?? false;
    }

    public function rules(): array
    {
        /** @var City|null $city */
        $city = $this->route('city');
        $stateCode = strtoupper((string) $this->input('state_code'));
        $states = config('indian_states', []);
        $stateNames = array_column($states, 'name');
        $stateCodes = array_column($states, 'code');

        return [
            'name' => ['required', 'string', 'min:2', 'max:120', Rule::unique('cities', 'name')
                ->where('state_code', $stateCode)
                ->ignore($city?->id)],
            'state' => ['required', 'string', Rule::in($stateNames)],
            'state_code' => ['required', 'string', 'size:2', 'alpha', 'uppercase', Rule::in($stateCodes)],
            'is_active' => ['required', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (! is_string($this->input('state_code'))) {
            return;
        }

        $stateCode = strtoupper(trim($this->input('state_code')));
        $state = collect(config('indian_states', []))->firstWhere('code', $stateCode);

        $this->merge([
            'state' => $state['name'] ?? $this->input('state'),
            'state_code' => $stateCode,
        ]);
    }
}
