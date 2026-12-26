<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class ReorderUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('users.update') ?? false;
    }

    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'exists:users,id', 'different:target_id'],
            'target_id' => ['required', 'integer', 'exists:users,id'],
            'placement' => ['required', 'in:before,after'],
            'scope' => ['sometimes', 'nullable', 'in:users,hosts'],
        ];
    }

    /** The list the move was made on: 'users' (boys and accounts with no type yet) or 'hosts' (girls). */
    public function scope(): string
    {
        return $this->validated('scope') ?: 'users';
    }
}
