<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Whether a member is listed in Explore, Home's Active list and random calls; administrators can hide a member. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'explore_visible')) {
            return;
        }
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('explore_visible')->default(true)->after('is_verified')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'explore_visible')) {
            return;
        }
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['explore_visible']);
            $table->dropColumn('explore_visible');
        });
    }
};
