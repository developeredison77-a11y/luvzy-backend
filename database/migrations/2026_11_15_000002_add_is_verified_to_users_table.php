<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_verified')->default(false)->index();
        });

        DB::table('users')
            ->whereIn('id', DB::table('user_profiles')->select('user_id')->whereRaw("LOWER(TRIM(account_type)) = 'boy'"))
            ->update(['is_verified' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('is_verified');
        });
    }
};
