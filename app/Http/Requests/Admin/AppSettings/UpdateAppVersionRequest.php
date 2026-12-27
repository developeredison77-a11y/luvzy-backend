<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\AppSettings;

use App\Models\AppSetting;
use App\Rules\PlayStoreUrl;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\RequiredIf;

final class UpdateAppVersionRequest extends AppSettingsSectionRequest
{
    private const VERSION = '/^\d{1,4}\.\d{1,4}\.\d{1,4}$/';

    protected function sectionRules(): array
    {
        return [
            'android_update_enabled' => ['required', 'boolean'],
            'android_latest_version' => ['nullable', 'string', 'regex:'.self::VERSION],
            'android_min_version' => ['nullable', 'string', 'regex:'.self::VERSION],
            'android_update_mode' => ['required', Rule::in([AppSetting::UPDATE_OPTIONAL, AppSetting::UPDATE_MANDATORY])],
            // The update screen needs somewhere to send the member as soon as a version floor exists.
            'android_update_url' => ['nullable', 'string', 'max:500', $this->urlRequired(), new PlayStoreUrl],
            'android_update_message' => ['nullable', 'string', 'max:500', self::PLAIN_TEXT],
        ];
    }

    /** Needed only while the update feature is on and a version exists; switching it off never fails on a missing link. */
    private function urlRequired(): RequiredIf
    {
        return Rule::requiredIf(fn (): bool => $this->boolean('android_update_enabled')
            && (filled($this->input('android_latest_version')) || filled($this->input('android_min_version'))));
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $latest = $this->input('android_latest_version');
            $minimum = $this->input('android_min_version');
            if (is_string($latest) && is_string($minimum) && ! $validator->errors()->hasAny(['android_latest_version', 'android_min_version']) && version_compare($minimum, $latest, '>')) {
                $validator->errors()->add('android_min_version', 'The minimum version cannot be higher than the latest version.');
            }
        }];
    }
}
