<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateStorySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('stories.settings.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'media_review_required' => ['required', 'boolean'],
            'expiration_days' => ['required', 'integer', 'between:1,7'],
            'max_image_size_kb' => ['required', 'integer', 'between:256,20480'],
            'max_video_size_kb' => ['required', 'integer', 'between:1024,204800'],
            'max_video_duration_seconds' => ['required', 'integer', 'between:5,180'],
            'daily_submission_limit' => ['required', 'integer', 'between:1,20'],
            'comments_enabled' => ['required', 'boolean'],
            'reactions_enabled' => ['required', 'boolean'],
        ];
    }
}
