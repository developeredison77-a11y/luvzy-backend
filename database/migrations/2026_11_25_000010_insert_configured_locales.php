<?php

declare(strict_types=1);

use App\Services\Localization\LocalizationCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Add missing language reference rows without changing existing admin-controlled language records. */
return new class extends Migration
{
    public function up(): void
    {
        $path = resource_path('i18n/languages.json');
        $payload = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $languages = $payload['languages'] ?? null;
        if (! is_array($languages)) {
            throw new RuntimeException('The configured language catalogue is invalid.');
        }

        $now = now();
        foreach ($languages as $language) {
            DB::table('languages')->insertOrIgnore([
                'code' => $language['code'],
                'name' => $language['name'],
                'native_name' => $language['native_name'],
                'direction' => $language['direction'],
                'plural_rule' => $language['plural_rule'],
                'display_order' => $language['display_order'],
                'is_active' => $language['is_active'],
                'is_fallback' => $language['is_fallback'],
                'published_version' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        app(LocalizationCache::class)->flush();
    }

    public function down(): void
    {
        // These rows may have acquired published translations or member preferences. Preserve them on rollback.
    }
};
