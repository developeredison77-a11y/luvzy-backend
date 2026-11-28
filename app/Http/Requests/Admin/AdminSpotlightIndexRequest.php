<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class AdminSpotlightIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('spotlight.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'tab' => ['sometimes', 'in:dashboard,bookings,calendar,settings'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'in:confirmed,active,upcoming,completed,cancelled'],
            'gender' => ['sometimes', 'nullable', 'in:boy,girl'],
            'sort' => ['sometimes', 'in:reference,user_name_snapshot,gender_category,day_count,coins_charged,status,created_at'],
            'direction' => ['sometimes', 'in:asc,desc'],
            'per_page' => ['sometimes', 'integer', 'in:10,20,50'],
        ];
    }
}
