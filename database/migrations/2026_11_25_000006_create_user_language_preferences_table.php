<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A member's chosen language. No backfill: a member without a row is shown English. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_language_preferences')) {
            return;
        }

        Schema::create('user_language_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('language_id')->constrained('languages')->restrictOnDelete();
            $table->string('source', 16);
            $table->string('client', 10)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('user_language_preferences') && DB::table('user_language_preferences')->exists()) {
            throw new RuntimeException('Language preferences are member data. Export and archive them before rolling back this migration.');
        }

        Schema::dropIfExists('user_language_preferences');
    }
};
