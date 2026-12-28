<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('story_reports', function (Blueprint $table): void {
            $table->boolean('is_sensitive')->default(false);
            $table->boolean('legal_hold')->default(false);
            $table->index(['is_sensitive', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('story_reports', function (Blueprint $table): void {
            $table->dropIndex(['is_sensitive', 'status']);
            $table->dropColumn(['is_sensitive', 'legal_hold']);
        });
    }
};
