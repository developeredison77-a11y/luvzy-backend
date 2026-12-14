<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coin_packages', function (Blueprint $table): void {
            // Optional marketing image on the public disk: coin-packages/{id}/{uuid}.(jpg|png|webp). Null = clients use built-in art.
            $table->string('image_path')->nullable()->after('promotional_label');
        });
    }

    public function down(): void
    {
        Schema::table('coin_packages', function (Blueprint $table): void {
            $table->dropColumn('image_path');
        });
    }
};
