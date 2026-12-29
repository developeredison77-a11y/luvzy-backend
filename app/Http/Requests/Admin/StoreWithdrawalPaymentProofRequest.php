<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Rules\MaxImageDimensions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreWithdrawalPaymentProofRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('withdrawals.execute') ?? false;
    }

    public function rules(): array
    {
        return [
            // bail: a file that is not one of these images is never handed to the dimension check.
            'proof' => ['bail', 'required', 'file', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp', 'max:5120', new MaxImageDimensions(8000, 8000)],
            'note' => ['required', 'string', 'max:1000'],
        ];
    }
}
