<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateUserPresenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('users.update') ?? false;
    }

    public function rules(): array
    {
        return [
            'presence' => ['required', 'in:online,offline'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
