<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateCommunicationSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user?->status !== 'active') {
            return false;
        }
        $user->loadMissing('profile');

        return $user->profile?->account_type === 'girl';
    }

    public function rules(): array
    {
        return [
            'video_call_enabled' => ['required', 'boolean'],
            'audio_call_enabled' => ['required', 'boolean'],
            'chat_enabled' => ['required', 'boolean'],
            // Optional stale-write guard: the values the client last loaded. Each key is optional.
            'expected' => ['sometimes', 'nullable', 'array'],
            'expected.video_call_enabled' => ['sometimes', 'boolean'],
            'expected.audio_call_enabled' => ['sometimes', 'boolean'],
            'expected.chat_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /** A girl can switch any of the three off, but not all three: members must still be able to reach her. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if ($this->boolean('video_call_enabled') || $this->boolean('audio_call_enabled') || $this->boolean('chat_enabled')) {
                return;
            }

            $validator->errors()->add('communication', 'Keep at least one of video calls, audio calls or chat turned on.');
        }];
    }
}
