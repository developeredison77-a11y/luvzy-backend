<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Location;

use Illuminate\Foundation\Http\FormRequest;

final class ResolveCityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ];
    }
}
