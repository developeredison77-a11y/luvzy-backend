<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateStoryStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('stories.moderate') ?? false;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:removed'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
