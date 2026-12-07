<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

final class ExportGiftsRequest extends AdminGiftIndexRequest
{
    public function authorize(): bool
    {
        return parent::authorize() && $this->user('admin')->hasPermission('exports.create');
    }

    public function rules(): array
    {
        return parent::rules() + [
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
