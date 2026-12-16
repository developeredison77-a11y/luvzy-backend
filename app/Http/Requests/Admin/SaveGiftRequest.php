<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Calls\GiftDailyCapService;
use App\Support\GiftImage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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

    /**
     * An active gift must fit inside the per-pair daily limit (which is never above the per-boy limit); otherwise nobody
     * could ever send it. Applies to creating, editing the price of and activating a gift.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('coin_price') || $validator->errors()->has('is_active') || ! $this->boolean('is_active')) {
                return;
            }
            $cap = app(GiftDailyCapService::class)->caps()['pair'];
            $price = (int) $this->input('coin_price');
            if ($price > $cap) {
                $validator->errors()->add('coin_price', 'This price ('.number_format($price).' coins) is higher than the daily limit per boy and host ('.number_format($cap).' coins), so the gift could never be sent. Lower the price or raise the limit on the Gifts page first.');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'code.prohibited' => 'The code of a gift cannot be changed.',
        ];
    }
}
