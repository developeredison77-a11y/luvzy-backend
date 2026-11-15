<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateStoryReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('reports.review') ?? false;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:open,under_review,resolved,dismissed'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
