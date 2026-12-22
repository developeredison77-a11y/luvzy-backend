<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\ConfirmsNegativeMargin;
use App\Support\CoinPackageImage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class SaveCoinPackageRequest extends FormRequest
{
    use ConfirmsNegativeMargin;

    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('coin_packages.manage') ?? false;
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkMargin($validator)];
    }

    protected function marginProposal(): array
    {
        return ['package' => [
            'id' => $this->route('package')?->id,
            'coins' => (int) $this->input('coin_amount') + (int) $this->input('bonus_coins'),
            'price_minor' => (int) $this->input('price_minor'),
            'active' => $this->boolean('is_active'),
        ]];
    }

    public function rules(): array
    {
        $package = $this->route('package');

        return [
            'code' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('coin_packages', 'code')->ignore($package?->id)],
            'name' => ['required', 'string', 'max:120'],
            'coin_amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'bonus_coins' => ['required', 'integer', 'min:0', 'max:100000000'],
            'price_minor' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'is_active' => ['required', 'boolean'],
            'available_from' => ['nullable', 'date'],
            'available_until' => ['nullable', 'date', 'after_or_equal:available_from'],
            'display_order' => ['required', 'integer', 'min:0', 'max:65535', Rule::unique('coin_packages', 'display_order')->ignore($package?->id)],
            'promotional_label' => ['nullable', 'string', 'max:80'],
            'is_first_purchase_only' => ['sometimes', 'boolean'],
            // Checked by content (finfo mime, then GD decode in CoinPackageImage), never by the client's extension. No svg, no gif.
            'image' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp', 'max:'.CoinPackageImage::MAX_KB,
                'dimensions:min_width='.CoinPackageImage::MIN_PIXELS.',min_height='.CoinPackageImage::MIN_PIXELS.',max_width='.CoinPackageImage::MAX_PIXELS.',max_height='.CoinPackageImage::MAX_PIXELS],
            'remove_image' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:1000'],
            // Needed only when this price leaves no margin against the host share (audited by the controller).
            'confirm_negative_margin' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'display_order.unique' => 'This listing position is already assigned to another package.',
        ];
    }
}
