<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_automatic_settings')) {
            // One row. The master switch is its own column so turning it off never touches the per-type or per-audience flags.
            Schema::create('notification_automatic_settings', function (Blueprint $table): void {
                $table->id();
                $table->boolean('master_enabled')->default(true);
                $table->boolean('boys_enabled')->default(true);
                $table->boolean('girls_enabled')->default(true);
                $table->foreignId('updated_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('user_notification_overrides')) {
            Schema::create('user_notification_overrides', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('template_key', 64);
                $table->boolean('enabled');
                $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
                $table->string('reason', 1000)->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'template_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notification_overrides');
        Schema::dropIfExists('notification_automatic_settings');
    }
};
