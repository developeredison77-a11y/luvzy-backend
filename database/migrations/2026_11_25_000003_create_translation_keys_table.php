<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per translation key in the English catalogue (resources/i18n/catalogue/en). Keys are never deleted: keys
 * that leave the catalogue get deprecated_at. source_hash is the hash of the current English text, written by the
 * sync; a translation is stale when its own source_hash differs from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('translation_keys')) {
            return;
        }

        Schema::create('translation_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('translation_group_id')->constrained('translation_groups')->restrictOnDelete();
            $table->string('key', 191)->unique();
            $table->string('note', 500)->nullable();
            $table->json('clients')->nullable();
            $table->boolean('is_plural')->default(false);
            $table->json('placeholders')->nullable();
            $table->unsignedSmallInteger('max_length')->nullable();
            $table->string('review_level', 16)->nullable();
            $table->string('document', 40)->nullable();
            $table->char('source_hash', 64)->nullable();
            $table->timestamp('deprecated_at')->nullable();
            $table->timestamps();
            $table->index(['translation_group_id', 'deprecated_at', 'key'], 'translation_keys_group_deprecated_key_idx');
        });
    }

    public function down(): void
    {
        foreach (['translation_versions', 'user_language_preferences'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("Published translation versions and language preferences are evidence. Export and archive {$table} before rolling back this migration.");
            }
        }

        Schema::dropIfExists('translation_keys');
    }
};
