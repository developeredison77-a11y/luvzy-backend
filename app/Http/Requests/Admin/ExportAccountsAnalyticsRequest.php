<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Admin\AccountsAnalytics\ProviderRegistry;
use Illuminate\Validation\Rule;

final class ExportAccountsAnalyticsRequest extends AccountsAnalyticsIndexRequest
{
    public function authorize(): bool
    {
        return parent::authorize() && $this->user('admin')->hasPermission('exports.create');
    }

    public function rules(): array
    {
        return parent::rules() + [
            'dataset' => ['required', 'string', Rule::in(array_keys(app(ProviderRegistry::class)->exportDatasets()))],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
