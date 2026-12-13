<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per completed call: the caller's 1-5 star rating of the host, or a "skipped" marker so the app
        // never asks again. Skipped rows have no stars and are left out of every average and history.
        Schema::create('call_ratings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('call_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rater_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('rated_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('stars')->nullable();
            $table->string('comment', 300)->nullable();
            $table->boolean('skipped')->default(false);
            $table->timestamps();
            $table->unique('call_session_id');
            $table->index(['rated_user_id', 'skipped', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_ratings');
    }
};
