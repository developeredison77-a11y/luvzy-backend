<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class SaveNotificationTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('notifications.templates.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:160'],
            'message' => ['required', 'string', 'min:2', 'max:1000'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
