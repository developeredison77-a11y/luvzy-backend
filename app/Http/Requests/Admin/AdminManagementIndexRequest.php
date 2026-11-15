<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class AdminManagementIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('admins.manage') ?? false;
    }

    public function rules(): array
    {
        return ['per_page' => ['sometimes', 'nullable', 'in:10,25,50,100']];
    }
}
