<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\ConfirmsNegativeMargin;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateCoinRevenueSettingsRequest extends FormRequest
{
    use ConfirmsNegativeMargin;

    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('coin_revenue.manage') ?? false;
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkMargin($validator)];
    }

    protected function marginProposal(): array
    {
        // The default commission setting is not part of the margin: billing never applies it (only host plans' commissions).
        return ['inr_per_coin' => (string) $this->input('inr_per_coin')];
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000'],
            // Needed only when the new coin value leaves no margin against the cheapest pack (audited in the settings revision).
            'confirm_negative_margin' => ['sometimes', 'boolean'],
            'effective_from' => ['required', 'date'],
            // Plain form only (e.g. 0.20, not .2 or +0.2): this exact string prices every chat pack and call.
            'inr_per_coin' => ['required', 'numeric', 'decimal:1,6', 'regex:/^(0|[1-9]\d{0,6})\.\d{1,6}$/', 'gt:0', 'max:1000000'],
            'coin_active' => ['required', 'boolean'],
            'default_host_commission_percent' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'minimum_settlement_minor' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            // Days new host earnings stay pending before they can be withdrawn. Omitted: the current value is kept.
            'earnings_hold_days' => ['sometimes', 'required', 'integer', 'min:0', 'max:90'],
            'currency_code' => ['required', 'in:INR'],
            'sale_tax_configured' => ['required', 'boolean'],
            'sale_tax_basis' => ['nullable', 'required_if:sale_tax_configured,1', 'in:inclusive,exclusive'],
            'sale_tax_percent' => ['nullable', 'required_if:sale_tax_configured,1', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'razorpay_fee_percent' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:100'],
            'razorpay_active' => ['required', 'boolean'],
            'razorpay_fixed_fee_minor' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'razorpay_fee_tax_percent' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'audio_configured' => ['required', 'boolean'],
            'audio_cost_minor' => ['nullable', 'required_if:audio_configured,1', 'integer', 'min:0', 'max:1000000000'],
            'audio_currency_code' => ['nullable', 'required_if:audio_configured,1', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'audio_currency_minor_digits' => ['required', 'integer', 'in:0,2,3'],
            'audio_inr_per_currency_unit' => ['nullable', 'required_if:audio_configured,1', 'numeric', 'decimal:1,6', 'gt:0', 'max:1000000'],
            'audio_billable_participants' => ['required', 'integer', 'min:1', 'max:10'],
            'video_configured' => ['required', 'boolean'],
            'video_cost_minor' => ['nullable', 'required_if:video_configured,1', 'integer', 'min:0', 'max:1000000000'],
            'video_currency_code' => ['nullable', 'required_if:video_configured,1', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'video_currency_minor_digits' => ['required', 'integer', 'in:0,2,3'],
            'video_tier' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9_-]+$/'],
            'video_inr_per_currency_unit' => ['nullable', 'required_if:video_configured,1', 'numeric', 'decimal:1,6', 'gt:0', 'max:1000000'],
            'video_billable_participants' => ['required', 'integer', 'min:1', 'max:10'],
        ];
    }
}
