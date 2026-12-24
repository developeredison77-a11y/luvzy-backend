<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\AppSettings;

use Illuminate\Validation\Rule;

final class UpdateAppMaintenanceRequest extends AppSettingsSectionRequest
{
    protected function sectionRules(): array
    {
        // One copy is shared by the app and the website, so it is needed as soon as either is switched on.
        $either = Rule::requiredIf(fn (): bool => $this->boolean('android_maintenance_enabled') || $this->boolean('website_maintenance_enabled'));

        return [
            'android_maintenance_enabled' => ['required', 'boolean'],
            'website_maintenance_enabled' => ['required', 'boolean'],
            'maintenance_title' => ['nullable', $either, 'string', 'max:120', self::PLAIN_TEXT],
            'maintenance_description' => ['nullable', $either, 'string', 'max:1000', self::PLAIN_TEXT],
            'maintenance_restore_message' => ['nullable', $either, 'string', 'max:255', self::PLAIN_TEXT],
        ];
    }
}
