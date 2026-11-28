<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class CitiesModuleRemovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_cities_routes_and_catalog_schema_are_removed(): void
    {
        self::assertFalse(Route::has('admin.cities.index'));
        self::assertFalse(Route::has('api.app.cities.index'));
        self::assertFalse(Schema::hasTable('cities'));
        self::assertFalse(Schema::hasColumn('user_profiles', 'city_id'));
        self::assertTrue(Schema::hasColumn('user_profiles', 'city'));

        $this->get('/admin/cities')->assertNotFound();
        $this->getJson('/api/v1/app/cities')->assertNotFound();
    }

    public function test_cleanup_migration_preserves_linked_city_names_in_blank_profile_text(): void
    {
        Schema::create('cities', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::table('user_profiles', fn (Blueprint $table) => $table->unsignedBigInteger('city_id')->nullable());

        $cityId = DB::table('cities')->insertGetId(['name' => 'Catalog City']);
        $nullCityProfile = User::factory()->create()->profile()->create(['account_type' => 'boy']);
        $blankCityProfile = User::factory()->create()->profile()->create(['account_type' => 'girl', 'city' => '   ']);
        $tabCityProfile = User::factory()->create()->profile()->create(['account_type' => 'girl', 'city' => "\t "]);
        $lineBreakCityProfile = User::factory()->create()->profile()->create(['account_type' => 'girl', 'city' => "\r\n"]);
        $unicodeBlankCityProfile = User::factory()->create()->profile()->create(['account_type' => 'girl', 'city' => "\u{00a0}\u{2000}"]);
        $existingCityProfile = User::factory()->create()->profile()->create(['account_type' => 'girl', 'city' => 'Existing City']);

        DB::table('user_profiles')->whereIn('id', [$nullCityProfile->id, $blankCityProfile->id, $tabCityProfile->id, $lineBreakCityProfile->id, $unicodeBlankCityProfile->id, $existingCityProfile->id])->update(['city_id' => $cityId]);

        $migration = require database_path('migrations/2026_11_16_000008_remove_cities_module.php');
        $migration->up();

        $this->assertDatabaseHas('user_profiles', ['id' => $nullCityProfile->id, 'city' => 'Catalog City']);
        $this->assertDatabaseHas('user_profiles', ['id' => $blankCityProfile->id, 'city' => 'Catalog City']);
        $this->assertDatabaseHas('user_profiles', ['id' => $tabCityProfile->id, 'city' => 'Catalog City']);
        $this->assertDatabaseHas('user_profiles', ['id' => $lineBreakCityProfile->id, 'city' => 'Catalog City']);
        $this->assertDatabaseHas('user_profiles', ['id' => $unicodeBlankCityProfile->id, 'city' => 'Catalog City']);
        $this->assertDatabaseHas('user_profiles', ['id' => $existingCityProfile->id, 'city' => 'Existing City']);
        self::assertFalse(Schema::hasTable('cities'));
        self::assertFalse(Schema::hasColumn('user_profiles', 'city_id'));
    }
}
