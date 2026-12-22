<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateReferralSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('referrals.settings.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'rewards_enabled' => ['required', 'boolean'],
            'monthly_cap' => ['required', 'integer', 'min:0', 'max:1000'],
            'lifetime_cap' => ['present', 'nullable', 'integer', 'min:1', 'max:100000'],
            'hold_on_strong_risk' => ['required', 'boolean'],
        ];
    }
}
