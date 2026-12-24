<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\AppSettings;

use Illuminate\Foundation\Http\FormRequest;

/** One section of the App Settings page: its own fields plus a required reason that goes into the audit log, not into the settings. */
abstract class AppSettingsSectionRequest extends FormRequest
{
    /** Plain text only: no angle brackets, so copy can never carry markup. */
    protected const PLAIN_TEXT = 'not_regex:/[<>]/';

    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('app_settings.manage') ?? false;
    }

    /** @return array<string, mixed> */
    abstract protected function sectionRules(): array;

    /** @return array<string, mixed> */
    final public function rules(): array
    {
        return $this->sectionRules() + ['reason' => ['required', 'string', 'max:500', self::PLAIN_TEXT]];
    }

    /** The validated settings of this section, without the reason. @return array<string, mixed> */
    public function settings(): array
    {
        return array_diff_key($this->validated(), ['reason' => true]);
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
