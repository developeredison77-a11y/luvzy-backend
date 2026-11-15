<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class ReorderCityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('cities.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'city_id' => ['required', 'integer', 'exists:cities,id', 'different:target_id'],
            'target_id' => ['required', 'integer', 'exists:cities,id'],
            'placement' => ['required', 'in:before,after'],
        ];
    }
}
