<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stories', function (Blueprint $table): void {
            $table->foreignId('approved_by')->nullable()->after('user_id')->constrained('admin_users')->nullOnDelete();
            $table->string('thumbnail_path', 512)->nullable()->after('media_path');
            $table->text('rejection_reason')->nullable()->after('caption');
            $table->timestamp('approved_at')->nullable()->after('rejection_reason');
            $table->timestamp('published_at')->nullable()->after('approved_at');
            $table->index(['status', 'published_at', 'expires_at'], 'stories_publication_idx');
        });

        // Existing published stories remain visible with their existing expiry.
        // Null expiries receive the former one-day behavior for safe grandfathering.
        DB::table('stories')->where('status', 'active')->orderBy('id')->chunkById(200, function ($stories): void {
            foreach ($stories as $story) {
                $publishedAt = $story->created_at ? Carbon::parse($story->created_at) : now();
                DB::table('stories')->where('id', $story->id)->update([
                    'status' => 'approved',
                    'approved_at' => $publishedAt,
                    'published_at' => $publishedAt,
                    'expires_at' => $story->expires_at ?? $publishedAt->copy()->addDay(),
                ]);
            }
        });

        Schema::create('story_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(true);
            $table->unsignedTinyInteger('expiration_days')->default(1);
            $table->unsignedInteger('max_image_size_kb')->default(10240);
            $table->unsignedInteger('max_video_size_kb')->default(40960);
            $table->unsignedSmallInteger('max_video_duration_seconds')->default(60);
            $table->unsignedTinyInteger('daily_submission_limit')->default(5);
            $table->boolean('comments_enabled')->default(true);
            $table->boolean('reactions_enabled')->default(true);
            $table->timestamps();
        });
        DB::table('story_settings')->insert([
            'enabled' => true,
            'expiration_days' => 1,
            'max_image_size_kb' => 10240,
            'max_video_size_kb' => 40960,
            'max_video_duration_seconds' => 60,
            'daily_submission_limit' => 5,
            'comments_enabled' => true,
            'reactions_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('story_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('story_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('viewed_at')->useCurrent();
            $table->unique(['story_id', 'user_id'], 'story_views_once');
            $table->index(['user_id', 'viewed_at'], 'story_views_user_viewed_idx');
        });

        Schema::table('story_comments', function (Blueprint $table): void {
            $table->foreignId('parent_id')->nullable()->after('user_id')->constrained('story_comments')->cascadeOnDelete();
            $table->string('idempotency_key', 64)->nullable();
            $table->unique(['user_id', 'story_id', 'idempotency_key'], 'story_comments_user_story_idempotency_unique');
            $table->softDeletes();
            $table->index(['story_id', 'parent_id', 'created_at'], 'story_comments_thread_idx');
        });

        // Nullable key preserves all historical reports, including any legacy duplicates.
        // New reports get a unique story/user fingerprint to prevent repeated abuse.
        Schema::table('story_reports', function (Blueprint $table): void {
            $table->string('dedupe_key', 64)->nullable()->unique('story_reports_dedupe_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('story_reports', function (Blueprint $table): void {
            $table->dropUnique('story_reports_dedupe_key_unique');
            $table->dropColumn('dedupe_key');
        });
        Schema::table('story_comments', function (Blueprint $table): void {
            $table->dropIndex('story_comments_thread_idx');
            $table->dropUnique('story_comments_user_story_idempotency_unique');
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['idempotency_key', 'deleted_at']);
        });
        Schema::dropIfExists('story_views');
        Schema::dropIfExists('story_settings');
        Schema::table('stories', function (Blueprint $table): void {
            $table->dropIndex('stories_publication_idx');
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['thumbnail_path', 'rejection_reason', 'approved_at', 'published_at']);
        });
    }
};
