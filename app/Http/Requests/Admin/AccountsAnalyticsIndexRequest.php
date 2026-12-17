<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Admin\AccountsAnalytics\ProviderRegistry;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AccountsAnalyticsIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('accounts_analytics.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'tab' => ['sometimes', 'nullable', 'string', Rule::in(['overview', ...app(ProviderRegistry::class)->keys()])],
            'preset' => ['sometimes', 'nullable', 'string', Rule::in(Period::PRESETS)],
            // Dates are Asia/Kolkata calendar days.
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:preset,custom', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_if:preset,custom', 'required_with:from', 'after_or_equal:from'],
            'sms_status' => ['sometimes', 'nullable', 'in:sent,failed'],
            'sms_delivery' => ['sometimes', 'nullable', 'in:pending,delivered,failed,unknown'],
            'sms_purpose' => ['sometimes', 'nullable', 'string', 'max:40'],
            'sms_last4' => ['sometimes', 'nullable', 'digits:4'],
            'sms_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'nullable', 'in:10,25,50,100'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $from = $this->input('from');
            $to = $this->input('to');
            if ($validator->errors()->isNotEmpty() || ! is_string($from) || ! is_string($to) || $from === '' || $to === '') {
                return;
            }
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, Period::TIMEZONE);
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, Period::TIMEZONE);

            if ($start->lessThan(CarbonImmutable::createFromFormat('!Y-m-d', Period::MIN_DATE, Period::TIMEZONE))) {
                $validator->errors()->add('from', 'The start date cannot be before '.Period::MIN_DATE.'.');
            } elseif ($end->greaterThan(Period::today())) {
                $validator->errors()->add('to', 'The end date cannot be in the future.');
            } elseif ($start->diffInDays($end) + 1 > Period::MAX_SPAN_DAYS) {
                $validator->errors()->add('to', 'The date range cannot exceed '.Period::MAX_SPAN_DAYS.' days.');
            }
        }];
    }

    public function tab(): string
    {
        $tab = $this->safe()->input('tab');

        return is_string($tab) && $tab !== '' ? $tab : 'overview';
    }

    public function period(): Period
    {
        $data = $this->safe();

        return Period::fromInput($data->input('preset'), $data->input('from'), $data->input('to'));
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return array_filter(
            $this->safe()->only(['sms_status', 'sms_delivery', 'sms_purpose', 'sms_last4', 'sms_page', 'per_page']),
            static fn ($value): bool => $value !== null && $value !== '',
        );
    }
}
