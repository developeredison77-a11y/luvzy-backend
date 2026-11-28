<?php

declare(strict_types=1);

use App\Services\Localization\LocalizationCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('languages', function (Blueprint $table): void {
            $table->boolean('is_archived')->default(false)->index();
        });

        // Preserve translations, audit history and foreign-key references to earlier member choices.
        DB::table('languages')->whereNotIn('code', ['en', 'ml', 'ta', 'te', 'kn'])
            ->update(['is_archived' => true, 'updated_at' => now()]);
        app(LocalizationCache::class)->flush();
    }

    public function down(): void
    {
        Schema::table('languages', function (Blueprint $table): void {
            $table->dropColumn('is_archived');
        });
        app(LocalizationCache::class)->flush();
    }
};
