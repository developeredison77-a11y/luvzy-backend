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
            // An approval needs no reason; rejecting (shown to the member) and removing still do.
            'reason' => [$this->input('status') === 'approved' ? 'nullable' : 'required', 'string', 'max:1000'],
        ];
    }
}
