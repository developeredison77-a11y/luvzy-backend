<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Admin moderation controls: a hidden story stays in the database (and in its owner's list) but is never
        // shown to other members; a soft-deleted story disappears for everyone except admins and keeps its media.
        Schema::table('stories', function (Blueprint $table): void {
            $table->timestamp('hidden_at')->nullable()->after('expires_at');
            $table->foreignId('hidden_by')->nullable()->after('hidden_at')->constrained('admin_users')->nullOnDelete();
            $table->softDeletes()->after('hidden_by');
            $table->foreignId('deleted_by')->nullable()->after('deleted_at')->constrained('admin_users')->nullOnDelete();
            $table->index('hidden_at', 'stories_hidden_at_idx');
            $table->index('deleted_at', 'stories_deleted_at_idx');
        });
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table): void {
            $table->dropIndex('stories_hidden_at_idx');
            $table->dropIndex('stories_deleted_at_idx');
            $table->dropConstrainedForeignId('hidden_by');
            $table->dropConstrainedForeignId('deleted_by');
        });
        Schema::table('stories', function (Blueprint $table): void {
            $table->dropSoftDeletes();
            $table->dropColumn('hidden_at');
        });
    }
};
