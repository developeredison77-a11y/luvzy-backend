<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveHostCallPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('host_plans.manage') ?? false;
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
            'is_active' => ['required', 'boolean'],
            'is_default' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000000'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
