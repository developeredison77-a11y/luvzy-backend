<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

final class DashboardFiltersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ];
    }

    public function after(): array
    {
        return [static function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->getData();
            $from = $data['from'] ?? null;
            $to = $data['to'] ?? null;
            $timezone = config('app.timezone', 'UTC');

            try {
                $today = Carbon::now($timezone)->toDateString();
            } catch (\Throwable) {
                return;
            }

            if (($from && ! $to) || (! $from && $to)) {
                $validator->errors()->add('from', 'Choose both a start date and an end date.');
            }

            if ($from && $to && $to < $from) {
                $validator->errors()->add('to', 'The end date must be on or after the start date.');
            }

            if ($to && $to > $today) {
                $validator->errors()->add('to', 'The end date cannot be in the future in the selected reporting timezone.');
            }

            $rangeFrom = $from ? Carbon::parse($from, $timezone) : null;
            $rangeTo = $to ? Carbon::parse($to, $timezone) : null;
            if ($rangeFrom && $rangeTo && $rangeFrom->diffInDays($rangeTo) > 365) {
                $validator->errors()->add('from', 'The selected reporting period cannot exceed 366 days.');
            }
        }];
    }
}
