<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

final class HostEarningsQueryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'period' => ['sometimes', 'in:7d,30d,month'],
            'type' => ['sometimes', 'in:all,call,chat,gift,audio,video,adjustment'],
            'status' => ['sometimes', 'in:finalized,pending,under_review,approved,processing,completed,rejected,cancelled,failed'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
            'group' => ['sometimes', 'nullable', 'in:call'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $from = $this->query('date_from');
            $to = $this->query('date_to');
            if ($from && $to && $to < $from) {
                $validator->errors()->add('date_to', __('validation.earnings.date_range'));
            }
        });
    }
}
