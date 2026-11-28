<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Models\SupportConversation;
use App\Services\Support\SupportChatService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Contact us form: a topic, a subject and a message are required. The service re-checks lengths after cleaning the text. */
final class CreateSupportRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'topic' => ['required', 'string', Rule::in(array_keys(SupportConversation::TOPICS))],
            'subject' => ['required', 'string', 'min:'.SupportChatService::SUBJECT_MIN, 'max:'.SupportChatService::SUBJECT_MAX],
            'message' => ['required', 'string', 'min:'.SupportChatService::MESSAGE_MIN, 'max:'.SupportChatService::MAX_LENGTH],
        ];
    }

    public function messages(): array
    {
        return [
            'topic.required' => __('validation.support.topic_required'),
            'topic.in' => __('validation.support.topic_in'),
            'subject.required' => __('help.contact.subject_required'),
            'subject.min' => __('help.contact.subject_min', ['min' => SupportChatService::SUBJECT_MIN]),
            'subject.max' => __('help.contact.subject_max', ['max' => SupportChatService::SUBJECT_MAX]),
            'message.required' => __('help.contact.message_required'),
            'message.min' => __('help.contact.message_min', ['min' => SupportChatService::MESSAGE_MIN]),
            'message.max' => __('help.contact.message_max', ['max' => SupportChatService::MAX_LENGTH]),
        ];
    }
}
