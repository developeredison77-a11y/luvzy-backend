<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateHostPlanSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('host_plans.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            // At least one day, so a host cannot switch prices back and forth on members within a day.
            'minimum_change_interval_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'chat_low_message_warning_threshold' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
