<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Safety;

use Illuminate\Foundation\Http\FormRequest;

final class ListBlockedUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'include' => ['sometimes', 'nullable', 'string', 'in:chat'],
        ];
    }
}
