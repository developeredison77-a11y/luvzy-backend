<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coin_packages', function (Blueprint $table): void {
            // Welcome plan: a member may buy it only as his first paid coin purchase, once.
            $table->boolean('is_first_purchase_only')->default(false)->after('promotional_label');
        });
    }

    public function down(): void
    {
        Schema::table('coin_packages', function (Blueprint $table): void {
            $table->dropColumn('is_first_purchase_only');
        });
    }
};
