<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Website\Home;

use App\Support\Safety\ReportCategories;
use Illuminate\Foundation\Http\FormRequest;

final class StoryReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }

    public function rules(): array
    {
        return [
            'category' => ['required', 'in:'.implode(',', ReportCategories::storyCategories())],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
