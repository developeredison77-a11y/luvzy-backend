<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Admin\AccountsAnalytics\ProviderRegistry;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateAccountsAnalyticsSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('accounts_analytics.manage') ?? false;
    }

    public function rules(): array
    {
        $provider = app(ProviderRegistry::class)->get((string) $this->route('provider'));
        $rules = [
            'enabled' => ['required', 'boolean'],
            'config' => ['sometimes', 'array'],
            'reason' => ['required', 'string', 'max:500'],
        ];
        foreach ($provider->configRules() as $key => $rule) {
            $rules['config.'.$key] = $rule;
        }

        return $rules;
    }

    /**
     * Validated switch and config, with keys the provider does not define removed.
     *
     * @return array{enabled: bool, config: array<string, mixed>, reason: string}
     */
    public function payload(): array
    {
        $data = $this->validated();
        $provider = app(ProviderRegistry::class)->get((string) $this->route('provider'));

        return [
            'enabled' => (bool) $data['enabled'],
            'config' => array_intersect_key((array) ($data['config'] ?? []), $provider->defaultConfig()),
            'reason' => trim((string) $data['reason']),
        ];
    }
}
