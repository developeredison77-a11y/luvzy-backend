<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateStoryStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $permission = match ($this->input('status')) {
            'approved' => 'stories.approve',
            'rejected' => 'stories.reject',
            'removed' => 'stories.remove',
            default => null,
        };

        return $permission !== null && ($this->user('admin')?->hasPermission($permission) ?? false);
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:approved,rejected,removed'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
