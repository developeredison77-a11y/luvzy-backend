<?php

declare(strict_types=1);

use App\Services\Localization\LocalizationCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Historical migration: restore only locales still present in the configured catalogue. */
return new class extends Migration
{
    public function up(): void
    {
        $catalogue = json_decode((string) file_get_contents(resource_path('i18n/languages.json')), true, flags: JSON_THROW_ON_ERROR);
        $configured = collect($catalogue['languages'] ?? [])->keyBy('code');
        $now = now();

        foreach (['mr', 'gu', 'pa', 'ur', 'or', 'as'] as $code) {
            $language = $configured->get($code);
            if (! is_array($language)) {
                continue;
            }

            DB::table('languages')->insertOrIgnore([
                'code' => $code,
                'name' => $language['name'],
                'native_name' => $language['native_name'],
                'direction' => $language['direction'],
                'plural_rule' => $language['plural_rule'],
                'display_order' => $language['display_order'],
                'is_active' => false,
                'is_fallback' => false,
                'published_version' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('languages')->whereIn('code', $configured->keys()->all())->where('is_archived', true)
            ->update(['is_archived' => false, 'updated_at' => $now]);
        app(LocalizationCache::class)->flush();
    }

    public function down(): void
    {
        // These records can hold translations and member preferences. Preserve them on rollback.
    }
};
