<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

final class ExportUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        $admin = $this->user('admin');

        return $admin?->hasPermission('users.view') === true
            && $admin->hasPermission('exports.create');
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'in:active,suspended,deleted'],
            'account_type' => ['sometimes', 'nullable', 'in:boy,girl'],
            'presence' => ['sometimes', 'nullable', 'in:online,offline'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:from'],
            'sort' => ['sometimes', 'nullable', 'in:created_at,name,status,order_number'],
            'direction' => ['sometimes', 'nullable', 'in:asc,desc'],
            'scope' => ['sometimes', 'nullable', 'in:users,hosts'],
            'reason' => ['required', 'string', 'max:1000'],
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

    /** The list the export was started from: 'users' (never girls) or 'hosts' (girls only). */
    public function scope(): string
    {
        // A page that predates the scope field (stale Hosts JS) posts account_type=girl without it: that means Hosts.
        return $this->validated('scope') ?: ($this->validated('account_type') === 'girl' ? 'hosts' : 'users');
    }

    public function filters(): array
    {
        return array_filter(
            $this->safe()->only(['search', 'status', 'account_type', 'presence', 'from', 'to', 'sort', 'direction']),
            static fn ($value): bool => $value !== null && $value !== '',
        );
    }
}
