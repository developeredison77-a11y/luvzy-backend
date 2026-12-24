<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\AppSettings;

use App\Rules\PlayStoreUrl;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

final class UpdateAppMigrationRequest extends AppSettingsSectionRequest
{
    protected function sectionRules(): array
    {
        $enabled = Rule::requiredIf(fn (): bool => $this->boolean('migration_enabled'));

        return [
            'migration_enabled' => ['required', 'boolean'],
            'migration_app_name' => ['nullable', $enabled, 'string', 'max:60', self::PLAIN_TEXT],
            'migration_package_id' => ['nullable', $enabled, 'string', 'max:150', 'regex:'.PlayStoreUrl::PACKAGE_ID_PATTERN],
            'migration_store_url' => ['nullable', $enabled, 'string', 'max:500', new PlayStoreUrl],
            'migration_title' => ['nullable', $enabled, 'string', 'max:120', self::PLAIN_TEXT],
            'migration_description' => ['nullable', $enabled, 'string', 'max:1000', self::PLAIN_TEXT],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $package = $this->input('migration_package_id');
            $url = $this->input('migration_store_url');
            if (is_string($package) && is_string($url) && ! $validator->errors()->hasAny(['migration_package_id', 'migration_store_url']) && PlayStoreUrl::packageId($url) !== $package) {
                $validator->errors()->add('migration_package_id', 'The package id must match the id in the Play Store link.');
            }
        }];
    }
}
