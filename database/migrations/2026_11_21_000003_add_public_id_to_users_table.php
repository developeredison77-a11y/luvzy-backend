<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A short, permanent, random public code per member (e.g. "k7x9q2mb"). Website links use "{name-slug}-{code}"
 * (e.g. /u/meera-nair-k7x9q2mb) instead of the numeric id, so member ids are not exposed or guessable in URLs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'public_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('public_id', 16)->nullable()->unique()->after('id');
            });
        }

        DB::table('users')->whereNull('public_id')->orderBy('id')->select('id')->chunkById(500, function ($users): void {
            foreach ($users as $user) {
                DB::table('users')->where('id', $user->id)->update(['public_id' => User::newPublicId()]);
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'public_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropUnique(['public_id']);
                $table->dropColumn('public_id');
            });
        }
    }
};
