<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use App\Models\StorySetting;
use App\Rules\MaxImageDimensions;
use App\Services\Stories\StoryUploadLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

final class UploadProfileImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        $limits = app(StoryUploadLimits::class);
        $image = $this->file('profile_image');

        // A file PHP itself rejected (UPLOAD_ERR_INI_SIZE, ...) arrives as an invalid upload with no temp path.
        // Do not report it as "required": the member did send a file, it was just too large or broken.
        $presence = $image instanceof UploadedFile && ! $image->isValid() ? [] : ['required'];

        return [
            'profile_image' => [
                'bail',
                ...$presence,
                'file',
                'mimetypes:'.implode(',', $limits->imageMimeTypes()),
                'max:'.intdiv($limits->maxImageBytes(StorySetting::current()), 1024),
                new MaxImageDimensions(4096, 4096),
            ],
        ];
    }

    public function messages(): array
    {
        $limits = app(StoryUploadLimits::class);
        $size = $limits->megabytes($limits->maxImageBytes(StorySetting::current()));

        return [
            'profile_image.uploaded' => __('validation.profile_upload.uploaded', ['size' => $size]),
            'profile_image.max' => __('validation.profile_upload.too_large', ['size' => $size]),
            'profile_image.mimetypes' => __('validation.mimes', ['values' => implode(', ', $limits->imageExtensions())]),
        ];
    }
}
