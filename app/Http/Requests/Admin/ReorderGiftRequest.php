<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class ReorderGiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('gifts.settings.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'gift_id' => ['required', 'integer', 'exists:gifts,id', 'different:target_id'],
            'target_id' => ['required', 'integer', 'exists:gifts,id'],
            'placement' => ['required', 'in:before,after'],
        ];
    }
}
