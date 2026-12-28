<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use App\Models\StorySetting;
use App\Rules\MaxImageDimensions;
use App\Rules\SafeMemberText;
use App\Services\Stories\StoryUploadLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

final class UploadStoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        $limits = app(StoryUploadLimits::class);
        $settings = StorySetting::current();
        $maxKb = intdiv(max($limits->maxImageBytes($settings), $limits->maxVideoBytes($settings)), 1024);
        $media = $this->file('media');

        // A file PHP itself rejected (UPLOAD_ERR_INI_SIZE, ...) arrives as an invalid upload with no temp path.
        // Do not report it as "required": the member did send a file, it was just too large or broken.
        $presence = $media instanceof UploadedFile && ! $media->isValid() ? [] : ['required'];

        return [
            'media' => ['bail', ...$presence, 'file', 'mimetypes:'.implode(',', [...$limits->imageMimeTypes(), ...$limits->videoMimeTypes()]), 'max:'.$maxKb],
            'caption' => ['nullable', 'string', 'max:240', new SafeMemberText],
        ];
    }

    public function messages(): array
    {
        $limits = app(StoryUploadLimits::class);
        $settings = StorySetting::current();
        $image = $limits->megabytes($limits->maxImageBytes($settings));
        $video = $limits->megabytes($limits->maxVideoBytes($settings));
        $sizes = ['image' => $image, 'video' => $video];

        return [
            'media.uploaded' => __('validation.story_upload.uploaded', $sizes),
            'media.max' => __('validation.story_upload.too_large', $sizes),
            'media.mimetypes' => __('validation.mimes', ['values' => implode(', ', [...$limits->imageExtensions(), ...$limits->videoExtensions()])]),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $limits = app(StoryUploadLimits::class);
        $settings = StorySetting::current();
        $upload = $this->file('media');
        $mime = $upload instanceof UploadedFile && $upload->isValid() ? (string) $upload->getMimeType() : '';
        $validator->sometimes('media', [new MaxImageDimensions(4096, 4096)], fn (): bool => str_starts_with($mime, 'image/'));
        $validator->after(function (Validator $validator) use ($limits, $settings, $mime): void {
            $media = $this->file('media');
            if ($validator->errors()->has('media') || ! $media instanceof UploadedFile || ! $media->isValid()) {
                return;
            }
            $isImage = str_starts_with($mime, 'image/');
            $max = $isImage ? $limits->maxImageBytes($settings) : $limits->maxVideoBytes($settings);
            if ($media->getSize() > $max) {
                $validator->errors()->add('media', __($isImage ? 'validation.story_upload.image_max' : 'validation.story_upload.video_max', ['size' => $limits->megabytes($max)]));
            }
        });
    }
}
