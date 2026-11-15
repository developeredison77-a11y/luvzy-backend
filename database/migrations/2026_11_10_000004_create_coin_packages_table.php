<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coin_packages', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 80)->unique();
            $table->string('name', 120);
            $table->unsignedBigInteger('coin_amount');
            $table->unsignedBigInteger('bonus_coins')->default(0);
            $table->unsignedBigInteger('price_minor');
            $table->char('currency_code', 3)->default('INR');
            $table->boolean('is_active')->default(false);
            $table->date('available_from')->nullable();
            $table->date('available_until')->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->string('promotional_label', 80)->nullable();
            $table->timestamps();
            $table->index(['is_active', 'display_order']);
            $table->index(['available_from', 'available_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coin_packages');
    }
};
