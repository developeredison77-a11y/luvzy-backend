<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\NotificationTemplate;
use App\Rules\NotificationDeepLink;
use App\Rules\NotificationImagePath;
use App\Services\Admin\NotificationTemplateService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class SaveNotificationTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $admin = $this->user('admin');
        if (! ($admin?->hasPermission('notifications.templates.manage') ?? false)) {
            return false;
        }
        // An automatic (transactional) template is the same content the Automatic notifications page governs: it needs that permission too.
        $template = $this->route('template');
        if ($template instanceof NotificationTemplate && $template->kind === NotificationTemplate::KIND_AUTOMATIC) {
            return $admin->hasPermission('notifications.automatic.manage');
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:160'],
            'message' => ['required', 'string', 'min:2', 'max:1000'],
            'title_boys' => ['sometimes', 'nullable', 'string', 'min:2', 'max:160'],
            'message_boys' => ['sometimes', 'nullable', 'string', 'min:2', 'max:1000'],
            'title_girls' => ['sometimes', 'nullable', 'string', 'min:2', 'max:160'],
            'message_girls' => ['sometimes', 'nullable', 'string', 'min:2', 'max:1000'],
            'category' => ['sometimes', 'nullable', Rule::in(NotificationTemplateService::CATEGORIES)],
            'purpose' => ['sometimes', 'nullable', Rule::in([NotificationTemplate::PURPOSE_PROMOTIONAL, NotificationTemplate::PURPOSE_TRANSACTIONAL])],
            'enabled' => ['sometimes', 'boolean'],
            'deep_link' => ['sometimes', 'nullable', 'string', 'max:160', new NotificationDeepLink],
            'image_path' => ['sometimes', 'nullable', 'string', 'max:255', new NotificationImagePath],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    /** A `{token}` in a campaign template must be one the campaign sender fills (the member's first name). */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $template = $this->route('template');
            if ($template instanceof NotificationTemplate && $template->kind === NotificationTemplate::KIND_AUTOMATIC) {
                return;
            }
            // Only system notices (account, security) may be transactional: it bypasses the member's offers switch.
            $category = $this->input('category') ?: ($template instanceof NotificationTemplate ? $template->category : 'custom');
            $purpose = $this->input('purpose') ?: ($template instanceof NotificationTemplate ? $template->purpose : NotificationTemplate::PURPOSE_PROMOTIONAL);
            if ($purpose === NotificationTemplate::PURPOSE_TRANSACTIONAL && $category !== 'system') {
                $validator->errors()->add('purpose', 'Only a System template can be transactional.');
            }
            foreach (['title', 'message', 'title_boys', 'message_boys', 'title_girls', 'message_girls'] as $field) {
                foreach (NotificationTemplateService::placeholdersIn((string) $this->input($field)) as $token) {
                    if (! in_array($token, NotificationTemplateService::CAMPAIGN_PLACEHOLDERS, true)) {
                        $validator->errors()->add($field, 'Unknown placeholder {'.$token.'}. Allowed: {'.implode('}, {', NotificationTemplateService::CAMPAIGN_PLACEHOLDERS).'}.');
                    }
                }
            }
        }];
    }
}
