<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\AppSettings;

use App\Rules\PlayStoreUrl;
use Illuminate\Validation\Rule;

final class UpdateWebsiteBannerRequest extends AppSettingsSectionRequest
{
    protected function sectionRules(): array
    {
        $enabled = Rule::requiredIf(fn (): bool => $this->boolean('website_banner_enabled'));

        return [
            'website_banner_enabled' => ['required', 'boolean'],
            'website_banner_text' => ['nullable', $enabled, 'string', 'max:160', self::PLAIN_TEXT],
            'website_banner_url' => ['nullable', $enabled, 'string', 'max:500', new PlayStoreUrl],
            'website_banner_button_text' => ['nullable', $enabled, 'string', 'max:40', self::PLAIN_TEXT],
        ];
    }
}
