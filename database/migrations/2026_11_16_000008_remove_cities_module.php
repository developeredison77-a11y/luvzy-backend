<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_profiles') && Schema::hasTable('cities') && Schema::hasColumn('user_profiles', 'city_id')) {
            $this->preserveCityTextBeforeDroppingForeignKey();

            $hasCityForeignKey = collect(Schema::getForeignKeys('user_profiles'))
                ->contains(fn (array $foreignKey): bool => in_array('city_id', $foreignKey['columns'] ?? [], true));

            Schema::table('user_profiles', function (Blueprint $table) use ($hasCityForeignKey): void {
                if ($hasCityForeignKey) {
                    $table->dropForeign(['city_id']);
                }
                $table->dropColumn('city_id');
            });
        }

        Schema::dropIfExists('cities');

        if (Schema::hasTable('admin_permissions')) {
            $permissionId = DB::table('admin_permissions')->where('slug', 'cities.manage')->value('id');
            if ($permissionId !== null) {
                if (Schema::hasTable('admin_permission_role')) {
                    DB::table('admin_permission_role')->where('admin_permission_id', $permissionId)->delete();
                }
                DB::table('admin_permissions')->where('id', $permissionId)->delete();
            }
        }
    }

    private function preserveCityTextBeforeDroppingForeignKey(): void
    {
        DB::table('user_profiles')
            ->whereNotNull('city_id')
            ->orderBy('id')
            ->select(['id', 'city_id', 'city'])
            ->chunkById(500, function ($profiles): void {
                $profilesNeedingCity = $profiles->filter(fn ($profile): bool => $this->isBlankCity($profile->city));
                if ($profilesNeedingCity->isEmpty()) {
                    return;
                }

                $names = DB::table('cities')
                    ->whereIn('id', $profilesNeedingCity->pluck('city_id')->unique())
                    ->pluck('name', 'id');

                foreach ($profilesNeedingCity as $profile) {
                    $name = $names->get($profile->city_id);
                    if (is_string($name) && $name !== '') {
                        DB::table('user_profiles')->where('id', $profile->id)->update(['city' => $name]);
                    }
                }
            });
    }

    private function isBlankCity(?string $city): bool
    {
        return $city === null || preg_match('/\A[\s\p{Z}]*\z/u', $city) === 1;
    }

    public function down(): void
    {
        throw new LogicException('The Cities catalog and city IDs cannot be restored from this migration. Restore a verified pre-migration backup instead.');
    }
};
