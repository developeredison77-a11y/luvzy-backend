<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Admin\AccountsAnalytics\Razorpay\RazorpayTransactionsService;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Filters of the live Razorpay payment table. The range is bounded (31 days) because every cache miss calls Razorpay. */
final class AccountsAnalyticsRazorpayTransactionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('accounts_analytics.view') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'preset' => ['sometimes', 'nullable', 'string', Rule::in(Period::PRESETS)],
            // Dates are Asia/Kolkata calendar days.
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:preset,custom', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_if:preset,custom', 'required_with:from', 'after_or_equal:from'],
            'status' => ['sometimes', 'nullable', 'string', Rule::in(RazorpayTransactionsService::STATUSES)],
            'method' => ['sometimes', 'nullable', 'string', Rule::in(RazorpayTransactionsService::METHODS)],
            'min_amount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000000'],
            'max_amount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000000'],
            'search' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9_]{1,40}$/'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'in:25,50,100'],
        ];
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $from = $this->input('from');
            $to = $this->input('to');
            if (is_string($from) && is_string($to) && $from !== '' && $to !== '') {
                $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, Period::TIMEZONE);
                $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, Period::TIMEZONE);
                if ($start->lessThan(CarbonImmutable::createFromFormat('!Y-m-d', Period::MIN_DATE, Period::TIMEZONE))) {
                    $validator->errors()->add('from', 'The start date cannot be before '.Period::MIN_DATE.'.');

                    return;
                }
                if ($end->greaterThan(Period::today())) {
                    $validator->errors()->add('to', 'The end date cannot be in the future.');

                    return;
                }
            }
            $minAmount = $this->input('min_amount');
            $maxAmount = $this->input('max_amount');
            if (is_numeric($minAmount) && is_numeric($maxAmount) && (int) $maxAmount < (int) $minAmount) {
                $validator->errors()->add('max_amount', 'The maximum amount must not be below the minimum amount.');

                return;
            }
            $max = RazorpayTransactionsService::maxDays();
            if ($this->period()->days() > $max) {
                $validator->errors()->add(is_string($to) && $to !== '' ? 'to' : 'preset', 'The date range cannot exceed '.$max.' days.');
            }
        }];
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
            $this->safe()->only(['status', 'method', 'min_amount', 'max_amount', 'search', 'page', 'per_page']),
            static fn ($value): bool => $value !== null && $value !== '',
        );
    }
}
