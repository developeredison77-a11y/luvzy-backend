<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->timestamp('date_of_birth_confirmed_at')->nullable();
            // Admin user id of an admin confirmation; no foreign key, so removing an admin never touches profiles.
            $table->unsignedBigInteger('date_of_birth_confirmed_by')->nullable()->index();
            $table->string('date_of_birth_confirmation_source', 20)->nullable();
        });

        // Saved birth dates count as confirmed, except the placeholder older sign-ups were given (1 January of the
        // year 18 years before the account or profile was created) and accounts with no creation time, where the
        // placeholder cannot be ruled out. Those members, and members with no date, are asked.
        DB::table('user_profiles')
            ->join('users', 'users.id', '=', 'user_profiles.user_id')
            ->whereNotNull('user_profiles.date_of_birth')
            ->whereNotNull('users.created_at')
            ->select(['user_profiles.id', 'user_profiles.date_of_birth', 'users.created_at', 'user_profiles.created_at as profile_created_at'])
            ->chunkById(500, function ($profiles): void {
                foreach ($profiles as $profile) {
                    $birthDate = Carbon::parse($profile->date_of_birth)->toDateString();
                    foreach (array_filter([$profile->created_at, $profile->profile_created_at]) as $createdAt) {
                        if ($birthDate === Carbon::parse($createdAt)->subYears(18)->startOfYear()->toDateString()) {
                            continue 2;
                        }
                    }
                    DB::table('user_profiles')->where('id', $profile->id)
                        ->update(['date_of_birth_confirmed_at' => $profile->created_at, 'date_of_birth_confirmation_source' => 'backfill']);
                }
            }, 'user_profiles.id', 'id');
    }

    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->dropIndex(['date_of_birth_confirmed_by']);
            $table->dropColumn(['date_of_birth_confirmed_at', 'date_of_birth_confirmed_by', 'date_of_birth_confirmation_source']);
        });
    }
};
