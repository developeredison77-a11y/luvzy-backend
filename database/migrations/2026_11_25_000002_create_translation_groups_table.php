<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Translation groups ("modules"): the first segment of every translation key. Defined by resources/i18n/groups.json. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('translation_groups')) {
            return;
        }

        Schema::create('translation_groups', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 80);
            $table->string('description', 500)->nullable();
            $table->json('clients');
            $table->string('review_level', 16)->default('standard');
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['translation_versions', 'user_language_preferences'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("Published translation versions and language preferences are evidence. Export and archive {$table} before rolling back this migration.");
            }
        }

        Schema::dropIfExists('translation_groups');
    }
};
