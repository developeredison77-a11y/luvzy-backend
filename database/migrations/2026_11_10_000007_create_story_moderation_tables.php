<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('media_type', 20);
            $table->unsignedBigInteger('media_size_bytes')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at'], 'stories_status_created_idx');
            $table->index(['user_id', 'created_at'], 'stories_user_created_idx');
        });

        Schema::create('story_status_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('story_id')->constrained()->restrictOnDelete();
            $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('from_status', 20);
            $table->string('to_status', 20);
            $table->string('reason', 1000);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['story_id', 'created_at'], 'story_history_story_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('story_status_histories');
        Schema::dropIfExists('stories');
    }
};
