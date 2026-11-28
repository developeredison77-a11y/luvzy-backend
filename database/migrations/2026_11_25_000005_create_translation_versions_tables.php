<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Published translations. Each publish, rollback or English sync is one immutable version per language holding a
 * FULL snapshot: one JSON payload per group that has ever been published for that language. Never updated or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('translation_versions')) {
            Schema::create('translation_versions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('language_id')->constrained('languages')->restrictOnDelete();
                $table->unsignedInteger('version');
                $table->string('action', 12);
                $table->unsignedInteger('restored_from_version')->nullable();
                $table->json('groups_changed');
                $table->unsignedInteger('key_count')->default(0);
                // Share of English keys present in this snapshot, measured against English version source_version.
                $table->decimal('completion_percent', 5, 2)->default(0);
                $table->char('bundle_hash', 64);
                $table->unsignedInteger('source_version')->default(0);
                $table->foreignId('published_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
                $table->string('reason', 500)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->unique(['language_id', 'version'], 'translation_versions_language_version_unique');
            });
        }

        if (! Schema::hasTable('translation_version_groups')) {
            Schema::create('translation_version_groups', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('translation_version_id')->constrained('translation_versions')->restrictOnDelete();
                $table->foreignId('translation_group_id')->constrained('translation_groups')->restrictOnDelete();
                $table->longText('payload');
                $table->char('payload_hash', 64);
                $table->char('source_hash', 64)->nullable();
                $table->unsignedInteger('key_count')->default(0);
                $table->unique(['translation_version_id', 'translation_group_id'], 'translation_version_groups_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('translation_versions') && DB::table('translation_versions')->exists()) {
            throw new RuntimeException('Published translation versions are evidence of what members were shown. Export and archive them before rolling back this migration.');
        }

        Schema::dropIfExists('translation_version_groups');
        Schema::dropIfExists('translation_versions');
    }
};
