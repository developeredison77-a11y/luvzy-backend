<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateAdminRolePermissionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->roles()->where('slug', 'super-admin')->exists() ?? false;
    }

    public function rules(): array
    {
        return [
            'permission_ids' => ['required', 'array', 'min:1', 'max:200'],
            'permission_ids.*' => ['required', 'integer', 'distinct', 'exists:admin_permissions,id'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
