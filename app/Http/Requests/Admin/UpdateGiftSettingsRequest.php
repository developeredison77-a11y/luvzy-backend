<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateGiftSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('gifts.settings.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'per_call_gifts' => ['required', 'integer', 'min:1', 'max:500'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'per_call_gifts.max' => 'The per-call gift limit cannot be higher than 500.',
        ];
    }
}
