<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\ConfirmsNegativeMargin;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class SaveHostCallPlanRequest extends FormRequest
{
    use ConfirmsNegativeMargin;

    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('host_plans.manage') ?? false;
    }

    /** The sign-up default must be open to every new host, so it can never need withdrawals. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->boolean('is_default')) {
                return;
            }
            $minimum = $this->has('minimum_lifetime_withdrawal_minor')
                ? $this->input('minimum_lifetime_withdrawal_minor')
                : ($this->route('plan')?->minimum_lifetime_withdrawal_minor ?? 0);
            if (is_numeric($minimum) && (int) $minimum > 0) {
                $validator->errors()->add('minimum_lifetime_withdrawal_minor', $this->route('plan')?->is_default
                    ? 'The default plan is given to every new host, so its minimum lifetime withdrawals must stay at 0. Make another plan the default first.'
                    : 'A plan that needs withdrawals cannot be the default plan. Set its minimum lifetime withdrawals to 0 or keep it non-default.');
            }
        }, fn (Validator $validator) => $this->checkMargin($validator)];
    }

    protected function marginProposal(): array
    {
        return ['plan' => [
            'id' => $this->route('plan')?->id,
            'commission' => (string) $this->input('commission_percentage'),
            'active' => $this->boolean('is_active'),
        ]];
    }

    public function rules(): array
    {
        $plan = $this->route('plan');

        return [
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:140', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('host_call_plans', 'slug')->ignore($plan?->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'chat_message_limit' => ['required', 'integer', 'min:1', 'max:1000000'],
            'chat_coins_per_package' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'audio_coins_per_minute' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'video_coins_per_minute' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'commission_percentage' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'minimum_lifetime_withdrawal_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
            'is_active' => ['required', 'boolean'],
            'is_default' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000000'],
            'reason' => ['required', 'string', 'max:1000'],
            // Needed only when this commission leaves no margin against the cheapest pack (audited by the controller).
            'confirm_negative_margin' => ['sometimes', 'boolean'],
        ];
    }
}
