<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

final class ExportPaymentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $admin = $this->user('admin');

        return $admin?->hasPermission('payments.view') === true
            && $admin->hasPermission('exports.create');
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'in:created,processing,paid,failed,expired,refunded,partially_refunded'],
            'mode' => ['sometimes', 'nullable', 'in:test,live'],
            'platform' => ['sometimes', 'nullable', 'in:website,android,ios'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:from'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $from = $this->input('from');
            $to = $this->input('to');
            if ($validator->errors()->isNotEmpty() || ! is_string($from) || ! is_string($to)) {
                return;
            }

            if (Carbon::createFromFormat('!Y-m-d', $from)->diffInDays(Carbon::createFromFormat('!Y-m-d', $to)) > 366) {
                $validator->errors()->add('to', 'The selected date range may not exceed 366 days.');
            }
        }];
    }

    public function filters(): array
    {
        return array_filter(
            $this->safe()->only(['search', 'status', 'mode', 'platform', 'from', 'to']),
            static fn ($value): bool => $value !== null && $value !== '',
        );
    }
}
