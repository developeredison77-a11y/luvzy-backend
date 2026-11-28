<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The working copy of every translation (draft -> in_review -> approved) and its per-string history.
 * lock_version is the optimistic lock: UPDATE ... WHERE id = ? AND lock_version = ?, 0 rows means someone else saved.
 * Foreign keys restrict: values and revisions are removed only by LanguageService::delete for a never-published language.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('translation_values')) {
            Schema::create('translation_values', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('translation_key_id')->constrained('translation_keys')->restrictOnDelete();
                $table->foreignId('language_id')->constrained('languages')->restrictOnDelete();
                $table->text('value')->nullable();
                // JSON text on purpose (not a JSON column): searched with LIKE, and MySQL JSON columns are binary-collated and reorder keys.
                $table->text('plural_forms')->nullable();
                $table->string('status', 12)->default('draft');
                $table->string('origin', 16)->default('admin');
                $table->string('review_note', 500)->nullable();
                $table->foreignId('updated_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
                $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->char('value_hash', 64)->nullable();
                $table->char('source_hash', 64)->nullable();
                $table->char('seed_hash', 64)->nullable();
                $table->unsignedInteger('lock_version')->default(1);
                $table->timestamps();
                $table->unique(['language_id', 'translation_key_id'], 'translation_values_language_key_unique');
                $table->index(['language_id', 'status', 'translation_key_id'], 'translation_values_language_status_key_idx');
                $table->index(['language_id', 'source_hash'], 'translation_values_language_source_idx');
            });
        }

        if (! Schema::hasTable('translation_value_revisions')) {
            Schema::create('translation_value_revisions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('translation_value_id')->constrained('translation_values')->restrictOnDelete();
                $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
                $table->string('action', 20);
                $table->json('before')->nullable();
                $table->json('after')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['translation_value_id', 'id'], 'translation_value_revisions_value_idx');
            });
        }
    }

    public function down(): void
    {
        foreach (['translation_versions', 'user_language_preferences'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("Published translation versions and language preferences are evidence. Export and archive {$table} before rolling back this migration.");
            }
        }

        Schema::dropIfExists('translation_value_revisions');
        Schema::dropIfExists('translation_values');
    }
};
