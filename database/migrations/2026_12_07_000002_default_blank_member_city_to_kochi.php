<?php

declare(strict_types=1);

use App\Models\UserProfile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Boys and girls with no city are invisible to girls and blocked from Spotlight. Give them the default city.
return new class extends Migration
{
    public function up(): void
    {
        // Blank is checked in PHP (Unicode whitespace) instead of SQL so MySQL and SQLite agree.
        DB::table('user_profiles')
            ->whereIn('account_type', ['boy', 'girl'])
            ->select(['id', 'city'])
            ->chunkById(500, function ($profiles): void {
                $blankIds = $profiles
                    ->filter(fn ($profile): bool => UserProfile::normalizeCity($profile->city === null ? null : (string) $profile->city) === null)
                    ->pluck('id')
                    ->all();
                if ($blankIds !== []) {
                    DB::table('user_profiles')->whereIn('id', $blankIds)->update(['city' => 'Kochi']);
                }
            });
    }

    public function down(): void
    {
        // Nothing to undo: the old blank values cannot be told apart from cities members set themselves,
        // and putting blanks back would hide those members again.
    }
};
