<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\NotificationTemplate;
use App\Models\User;
use App\Rules\NotificationDeepLink;
use App\Rules\NotificationImagePath;
use App\Services\Admin\NotificationTemplateService;
use App\Services\Notifications\CampaignAudience;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Creates a campaign: a campaign template, optional content overrides, the audience, and when and how it is sent
 * (now or scheduled, expiry, quiet hours, frequency cap, dedupe window).
 */
final class StoreNotificationCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('notifications.templates.manage') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $maxIndividual = (int) config('notifications.max_individual_recipients', 50);

        return [
            'template_id' => ['required', 'integer', Rule::exists('notification_templates', 'id')
                ->where('channel', 'in_app')->where('kind', NotificationTemplate::KIND_CAMPAIGN)->where('enabled', true)->whereNull('deleted_at')],
            'title' => ['sometimes', 'nullable', 'string', 'min:2', 'max:160'],
            'message' => ['sometimes', 'nullable', 'string', 'min:2', 'max:1000'],
            'title_boys' => ['sometimes', 'nullable', 'string', 'min:2', 'max:160'],
            'message_boys' => ['sometimes', 'nullable', 'string', 'min:2', 'max:1000'],
            'title_girls' => ['sometimes', 'nullable', 'string', 'min:2', 'max:160'],
            'message_girls' => ['sometimes', 'nullable', 'string', 'min:2', 'max:1000'],
            'image_path' => ['sometimes', 'nullable', 'string', 'max:255', new NotificationImagePath],
            'deep_link' => ['sometimes', 'nullable', 'string', 'max:160', new NotificationDeepLink],
            'purpose' => ['sometimes', 'nullable', Rule::in([NotificationTemplate::PURPOSE_PROMOTIONAL, NotificationTemplate::PURPOSE_TRANSACTIONAL])],

            'audience_type' => ['required', Rule::in(CampaignAudience::AUDIENCES)],
            'profile_type' => ['required_if:audience_type,profile_type', 'nullable', 'in:boy,girl'],
            'target_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'target_user_ids' => ['nullable', 'array', 'max:'.$maxIndividual],
            'target_user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'audience_filters' => ['nullable', 'array'],
            'audience_filters.verification' => ['nullable', 'in:verified,unverified'],
            'audience_filters.activity' => ['nullable', 'in:active,inactive'],

            'schedule_type' => ['required', 'in:immediate,once,daily,daily_range'],
            'scheduled_at' => ['required_if:schedule_type,once', 'nullable', 'date', 'after:now'],
            'starts_on' => ['required_if:schedule_type,daily_range,daily', 'nullable', 'date', 'after_or_equal:today'],
            'ends_on' => ['required_if:schedule_type,daily_range', 'nullable', 'date', 'after_or_equal:starts_on'],
            'daily_send_time' => ['required_if:schedule_type,daily_range,daily', 'nullable', 'date_format:H:i'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'quiet_hours_start' => ['nullable', 'date_format:H:i', 'required_with:quiet_hours_end'],
            'quiet_hours_end' => ['nullable', 'date_format:H:i', 'required_with:quiet_hours_start'],
            'frequency_cap_per_day' => ['nullable', 'integer', 'min:1', 'max:20'],
            'dedupe_hours' => ['nullable', 'integer', 'min:0', 'max:720'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            // Only system notices (account, security) may bypass the member's offers switch.
            $template = NotificationTemplate::query()->find((int) $this->input('template_id'));
            $purpose = $this->input('purpose') ?: $template?->purpose;
            if ($template !== null && $purpose === NotificationTemplate::PURPOSE_TRANSACTIONAL && $template->category !== 'system') {
                $validator->errors()->add('purpose', 'Only a campaign from a System template can be sent as transactional.');
            }
            foreach (['title', 'message', 'title_boys', 'message_boys', 'title_girls', 'message_girls'] as $field) {
                foreach (NotificationTemplateService::placeholdersIn((string) $this->input($field)) as $token) {
                    if (! in_array($token, NotificationTemplateService::CAMPAIGN_PLACEHOLDERS, true)) {
                        $validator->errors()->add($field, 'Unknown placeholder {'.$token.'}. Allowed: {'.implode('}, {', NotificationTemplateService::CAMPAIGN_PLACEHOLDERS).'}.');
                    }
                }
            }
            if ($this->input('audience_type') === 'individual') {
                $ids = array_filter(array_map('intval', (array) $this->input('target_user_ids', [])));
                if ($this->filled('target_user_id')) {
                    $ids[] = (int) $this->input('target_user_id');
                }
                $ids = array_values(array_unique($ids));
                if ($ids === []) {
                    $validator->errors()->add('target_user_ids', 'Choose at least one member.');
                } elseif (User::query()->whereIn('id', $ids)->where('status', 'active')->count() !== count($ids)) {
                    $validator->errors()->add('target_user_ids', 'Every chosen member must have an active account.');
                }
            }
            $expiresAt = $this->input('expires_at');
            if ($expiresAt && $this->input('schedule_type') === 'once' && $this->filled('scheduled_at') && strtotime((string) $expiresAt) <= strtotime((string) $this->input('scheduled_at'))) {
                $validator->errors()->add('expires_at', 'The expiry must be after the scheduled time.');
            }
            if ($expiresAt && in_array($this->input('schedule_type'), ['daily', 'daily_range'], true) && $this->filled('starts_on') && strtotime((string) $expiresAt) <= strtotime((string) $this->input('starts_on'))) {
                $validator->errors()->add('expires_at', 'The expiry must be after the first send.');
            }
        }];
    }
}
