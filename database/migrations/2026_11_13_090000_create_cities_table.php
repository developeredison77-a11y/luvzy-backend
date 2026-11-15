<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cities', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('state', 120);
            $table->char('state_code', 2);
            $table->string('slug', 160)->unique();
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedSmallInteger('sort_order')->default(1000)->index();
            $table->timestamps();
            $table->unique(['name', 'state_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cities');
    }
};
