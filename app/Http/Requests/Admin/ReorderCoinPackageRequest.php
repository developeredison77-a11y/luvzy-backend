<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class ReorderCoinPackageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('coin_packages.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'package_id' => ['required', 'integer', 'exists:coin_packages,id', 'different:target_id'],
            'target_id' => ['required', 'integer', 'exists:coin_packages,id'],
            'placement' => ['required', 'in:before,after'],
        ];
    }
}
