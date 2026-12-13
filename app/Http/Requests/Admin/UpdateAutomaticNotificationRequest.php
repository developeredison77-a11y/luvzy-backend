<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Notifications\AutomaticNotificationKeys;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Every write of the Automatic notifications page. The rules follow the controller action:
 * updateSettings (master, global boys, global girls), updateType (one type's enabled, boys, girls),
 * setOverride (one member and one type) and resetOverrides (all of one member's overrides).
 * A change always carries a reason of 10 to 1000 characters.
 */
final class UpdateAutomaticNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('notifications.automatic.manage') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $reason = ['required', 'string', 'min:10', 'max:1000'];

        return match ($this->route()?->getActionMethod()) {
            'updateSettings' => [
                'master_enabled' => ['required_without_all:boys_enabled,girls_enabled', 'boolean'],
                'boys_enabled' => ['required_without_all:master_enabled,girls_enabled', 'boolean'],
                'girls_enabled' => ['required_without_all:master_enabled,boys_enabled', 'boolean'],
                'reason' => $reason,
            ],
            'updateType' => [
                'enabled' => ['required_without_all:boys_enabled,girls_enabled', 'boolean'],
                'boys_enabled' => ['required_without_all:enabled,girls_enabled', 'boolean'],
                'girls_enabled' => ['required_without_all:enabled,boys_enabled', 'boolean'],
                'reason' => $reason,
            ],
            'setOverride' => [
                'template_key' => ['required', 'string', Rule::in(AutomaticNotificationKeys::all())],
                // true or false sets the override; null removes it, so that type is inherited again.
                'enabled' => ['present', 'nullable', 'boolean'],
                'reason' => $reason,
            ],
            default => ['reason' => $reason],
        };
    }
}
