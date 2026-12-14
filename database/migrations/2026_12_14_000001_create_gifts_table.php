<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The shared in-call gift catalog. Priced in coins only. Rows used by call history are never deleted (deactivated instead).
        Schema::create('gifts', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 80)->unique();
            $table->string('name', 80);
            $table->unsignedInteger('coin_price');
            // gifts/{id}/{uuid}.(jpg|png|webp) on the public disk. Null = apps draw a built-in icon.
            $table->string('image_path', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->timestamps();
            $table->index(['is_active', 'display_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gifts');
    }
};
