<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('android_latest_version', 20)->nullable();
            $table->string('android_min_version', 20)->nullable();
            $table->string('android_update_url', 500)->nullable();
            $table->string('android_update_message', 500)->nullable();
            $table->string('android_update_mode', 16)->default('optional');
            $table->boolean('migration_enabled')->default(false);
            $table->string('migration_app_name', 60)->nullable();
            $table->string('migration_package_id', 150)->nullable();
            $table->string('migration_store_url', 500)->nullable();
            $table->string('migration_title', 120)->nullable();
            $table->string('migration_description', 1000)->nullable();
            $table->boolean('android_maintenance_enabled')->default(false);
            $table->boolean('website_maintenance_enabled')->default(false);
            $table->string('maintenance_title', 120)->nullable();
            $table->string('maintenance_description', 1000)->nullable();
            $table->string('maintenance_restore_message', 255)->nullable();
            $table->boolean('website_banner_enabled')->default(false);
            $table->string('website_banner_text', 160)->nullable();
            $table->string('website_banner_url', 500)->nullable();
            $table->string('website_banner_button_text', 40)->nullable();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });

        // The single row (id 1), everything off. updated_at stays null until an administrator saves a section.
        DB::table('app_settings')->insert(['id' => 1, 'created_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
    }
};
