<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Languages the product can be shown in. English is inserted here (active + fallback) so the app works before any
 * seeding; the other languages come from resources/i18n/languages.json through LanguageSeeder / i18n:sync.
 * Language codes are canonical BCP-47 (language lower-case, script Title-case) and never change after creation.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('languages')) {
            return;
        }

        Schema::create('languages', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 80);
            $table->string('native_name', 80);
            $table->string('direction', 3)->default('ltr');
            $table->string('plural_rule', 32)->default('other');
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('is_active')->default(false);
            $table->boolean('is_fallback')->default(false);
            $table->unsignedInteger('published_version')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['is_active', 'display_order'], 'languages_active_order_idx');
        });

        $now = now();
        DB::table('languages')->insertOrIgnore([
            'code' => 'en',
            'name' => 'English',
            'native_name' => 'English',
            'direction' => 'ltr',
            'plural_rule' => 'one_i1_v0',
            'display_order' => 1,
            'is_active' => true,
            'is_fallback' => true,
            'published_version' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        foreach (['translation_versions', 'user_language_preferences'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("Published translation versions and language preferences are evidence. Export and archive {$table} before rolling back this migration.");
            }
        }

        Schema::dropIfExists('languages');
    }
};
