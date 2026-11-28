<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('pending_profile_image_path', 512)->nullable();
            $table->string('profile_image_moderation_status', 20)->default('approved');
            $table->text('profile_image_moderation_reason')->nullable();
            $table->timestamp('profile_image_submitted_at')->nullable();
            $table->timestamp('profile_image_reviewed_at')->nullable();
            $table->foreignId('profile_image_reviewed_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->index(['profile_image_moderation_status', 'profile_image_submitted_at'], 'users_profile_image_review_idx');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex('users_profile_image_review_idx');
            $table->dropConstrainedForeignId('profile_image_reviewed_by');
            $table->dropColumn([
                'pending_profile_image_path',
                'profile_image_moderation_status',
                'profile_image_moderation_reason',
                'profile_image_submitted_at',
                'profile_image_reviewed_at',
            ]);
        });
    }
};
