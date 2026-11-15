<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class AdjustWalletRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('wallets.adjust') ?? false;
    }

    public function rules(): array
    {
        return [
            'direction' => ['required', 'in:credit,debit'],
            'units' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'idempotency_key' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
