<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Pause or resume a member's coin spending (paused automatically by a chargeback), with a recorded reason. */
final class UpdateUserCoinSpendingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('wallets.adjust') ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'coin_spending_paused' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
