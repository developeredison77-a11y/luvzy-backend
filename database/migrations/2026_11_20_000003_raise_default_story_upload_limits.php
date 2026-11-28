<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Raise only untouched defaults; preserve limits an administrator has explicitly configured.
        DB::table('story_settings')
            ->where('max_image_size_kb', 2048)
            ->where('max_video_size_kb', 35840)
            ->update([
                'max_image_size_kb' => 10240,
                'max_video_size_kb' => 40960,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Keep the higher limits; a rollback must not lower a live upload limit unexpectedly.
    }
};
