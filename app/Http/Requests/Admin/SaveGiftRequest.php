<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\GiftImage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveGiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('gifts.settings.manage') ?? false;
    }

    public function rules(): array
    {
        $creating = $this->route('gift') === null;

        return [
            // The code is the gift's stable name for seeding and support; it can be chosen once and never changes.
            'code' => $creating ? ['required', 'string', 'regex:/^[a-z0-9-]{2,80}$/', Rule::unique('gifts', 'code')] : ['prohibited'],
            'name' => ['required', 'string', 'max:80'],
            'coin_price' => ['required', 'integer', 'min:1', 'max:100000'],
            'is_active' => ['required', 'boolean'],
            'display_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:65535'],
            // Checked by content (finfo mime, then GD decode in GiftImage), never by the client's extension. No svg, no gif.
            'image' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp', 'max:'.GiftImage::MAX_KB,
                'dimensions:min_width='.GiftImage::MIN_PIXELS.',min_height='.GiftImage::MIN_PIXELS.',max_width='.GiftImage::MAX_PIXELS.',max_height='.GiftImage::MAX_PIXELS],
            'remove_image' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.prohibited' => 'The code of a gift cannot be changed.',
        ];
    }
}
