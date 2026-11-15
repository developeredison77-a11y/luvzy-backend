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
            $table->text('signup_latitude')->nullable();
            $table->text('signup_longitude')->nullable();
            $table->text('signup_location_accuracy_m')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->dropColumn(['signup_latitude', 'signup_longitude', 'signup_location_accuracy_m']);
        });
    }
};
