<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->json('interests')->nullable();
        });

        Schema::table('stories', function (Blueprint $table): void {
            $table->string('media_path', 512)->nullable();
            $table->string('caption', 240)->nullable();
        });

        Schema::create('user_interactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('target_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 16);
            $table->timestamps();
            $table->unique(['user_id', 'target_user_id', 'type'], 'user_interactions_unique');
            $table->index(['target_user_id', 'type', 'created_at'], 'user_interactions_received_idx');
        });

        Schema::create('community_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('body', 240);
            $table->timestamps();
            $table->index(['created_at', 'id']);
        });

        Schema::create('story_reactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('story_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('reaction', 8);
            $table->timestamps();
            $table->unique(['story_id', 'user_id']);
        });

        Schema::create('story_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('story_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('body', 240);
            $table->timestamps();
            $table->index(['story_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('story_comments');
        Schema::dropIfExists('story_reactions');
        Schema::dropIfExists('community_posts');
        Schema::dropIfExists('user_interactions');
        Schema::table('stories', function (Blueprint $table): void {
            $table->dropColumn(['media_path', 'caption']);
        });
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->dropColumn('interests');
        });
    }
};
