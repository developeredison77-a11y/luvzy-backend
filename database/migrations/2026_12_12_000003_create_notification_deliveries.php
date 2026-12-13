<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @return array<string, array<string, Closure(Blueprint): mixed>> table => column => definition */
    private function columns(): array
    {
        return [
            'user_notifications' => [
                'template_key' => fn (Blueprint $t) => $t->string('template_key', 64)->nullable(),
                'expires_at' => fn (Blueprint $t) => $t->timestamp('expires_at')->nullable(),
            ],
            'notification_campaigns' => [
                'title_boys' => fn (Blueprint $t) => $t->string('title_boys', 160)->nullable(),
                'message_boys' => fn (Blueprint $t) => $t->text('message_boys')->nullable(),
                'title_girls' => fn (Blueprint $t) => $t->string('title_girls', 160)->nullable(),
                'message_girls' => fn (Blueprint $t) => $t->text('message_girls')->nullable(),
                'image_path' => fn (Blueprint $t) => $t->string('image_path', 255)->nullable(),
                'deep_link' => fn (Blueprint $t) => $t->string('deep_link', 160)->nullable(),
                'purpose' => fn (Blueprint $t) => $t->string('purpose', 16)->default('promotional'),
                'expires_at' => fn (Blueprint $t) => $t->timestamp('expires_at')->nullable(),
                'target_user_ids' => fn (Blueprint $t) => $t->json('target_user_ids')->nullable(),
                'audience_filters' => fn (Blueprint $t) => $t->json('audience_filters')->nullable(),
                'quiet_hours_start' => fn (Blueprint $t) => $t->time('quiet_hours_start')->nullable(),
                'quiet_hours_end' => fn (Blueprint $t) => $t->time('quiet_hours_end')->nullable(),
                'frequency_cap_per_day' => fn (Blueprint $t) => $t->unsignedSmallInteger('frequency_cap_per_day')->nullable(),
                'dedupe_hours' => fn (Blueprint $t) => $t->unsignedSmallInteger('dedupe_hours')->nullable(),
            ],
            'user_profiles' => [
                'promotional_notifications_enabled' => fn (Blueprint $t) => $t->boolean('promotional_notifications_enabled')->default(true),
            ],
            'push_devices' => [
                'notifications_permission' => fn (Blueprint $t) => $t->string('notifications_permission', 16)->nullable(),
            ],
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('notification_deliveries')) {
            Schema::create('notification_deliveries', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_notification_id')->nullable()->constrained('user_notifications')->nullOnDelete();
                $table->string('template_key', 64)->nullable();
                $table->foreignId('campaign_id')->nullable()->constrained('notification_campaigns')->nullOnDelete();
                $table->foreignId('campaign_run_id')->nullable()->constrained('notification_campaign_runs')->nullOnDelete();
                $table->string('source', 16); // automatic | campaign
                $table->string('in_app_status', 16)->default('stored'); // stored | skipped
                $table->string('push_status', 16)->default('skipped'); // queued | accepted | failed | skipped. Never "delivered".
                $table->string('skip_reason', 32)->nullable();
                $table->unsignedSmallInteger('devices_targeted')->default(0);
                $table->unsignedSmallInteger('devices_accepted')->default(0);
                $table->unsignedSmallInteger('devices_failed')->default(0);
                $table->string('fcm_error', 64)->nullable();
                $table->timestamp('queued_at')->nullable();
                $table->timestamp('accepted_at')->nullable();
                $table->timestamp('failed_at')->nullable();
                $table->timestamp('opened_at')->nullable();
                $table->timestamp('clicked_at')->nullable();
                $table->timestamps();
                $table->index(['source', 'created_at']);
                $table->index(['template_key', 'created_at']);
                $table->index(['campaign_id', 'push_status']);
                $table->index(['user_id', 'created_at']);
            });
        }

        foreach ($this->columns() as $table => $columns) {
            foreach ($columns as $column => $define) {
                if (! Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $define($blueprint));
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');

        foreach ($this->columns() as $table => $columns) {
            $existing = array_values(array_filter(array_keys($columns), fn (string $column): bool => Schema::hasColumn($table, $column)));
            if ($existing !== []) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($existing));
            }
        }
    }
};
