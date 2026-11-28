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
        Schema::create('spotlight_legacy_featured_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_user_id')->index();
            $table->string('name_snapshot', 160)->nullable();
            $table->string('gender_snapshot', 16)->nullable();
            $table->timestamp('archived_at')->useCurrent();
        });

        if (Schema::hasColumn('users', 'is_featured')) {
            DB::table('users')->where('is_featured', true)->orderBy('id')->chunk(250, function ($users): void {
                foreach ($users as $user) {
                    DB::table('spotlight_legacy_featured_profiles')->insert([
                        'legacy_user_id' => $user->id,
                        'name_snapshot' => $user->name,
                        'gender_snapshot' => DB::table('user_profiles')->where('user_id', $user->id)->value('account_type'),
                        'archived_at' => now(),
                    ]);
                }
            });
        }

        Schema::create('spotlight_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('enabled')->default(true);
            $table->boolean('visible')->default(true);
            $table->json('pricing')->nullable();
            $table->unsignedSmallInteger('minimum_days')->default(1);
            $table->unsignedSmallInteger('maximum_days')->default(30);
            $table->unsignedSmallInteger('advance_days')->default(90);
            $table->string('timezone', 64)->default('UTC');
            $table->string('cancellation_policy', 500)->default('Admin cancellation refunds the original coin charge once.');
            $table->timestamps();
        });

        DB::table('spotlight_settings')->insert([
            'id' => 1,
            'enabled' => true,
            'visible' => true,
            'pricing' => json_encode(['one_day' => 150, 'three_day' => 400, 'seven_day' => 850, 'custom_per_day' => 150]),
            'minimum_days' => 1,
            'maximum_days' => 30,
            'advance_days' => 90,
            'timezone' => 'UTC',
            'cancellation_policy' => 'Admin cancellation refunds the original coin charge once.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('spotlight_bookings', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name_snapshot', 160);
            $table->string('gender_category', 16);
            $table->string('idempotency_key', 100);
            $table->string('package_code', 24);
            $table->unsignedSmallInteger('day_count');
            $table->unsignedBigInteger('coins_charged');
            $table->json('pricing_snapshot');
            $table->string('status', 16)->default('confirmed');
            $table->string('payment_status', 16)->default('paid');
            $table->string('debit_ledger_key', 100)->unique();
            $table->string('refund_ledger_key', 100)->nullable()->unique();
            $table->foreignId('cancelled_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->text('cancellation_reason')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['gender_category', 'status', 'created_at']);
        });

        Schema::create('spotlight_booking_dates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->constrained('spotlight_bookings')->restrictOnDelete();
            $table->date('spotlight_date');
            $table->timestamps();
            $table->unique(['booking_id', 'spotlight_date']);
            $table->index(['spotlight_date', 'booking_id']);
        });

        Schema::create('spotlight_slots', function (Blueprint $table): void {
            $table->id();
            $table->date('spotlight_date');
            $table->string('gender_category', 16);
            $table->string('status', 16)->default('available');
            $table->foreignId('booking_id')->nullable()->constrained('spotlight_bookings')->restrictOnDelete();
            $table->foreignId('blocked_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('block_reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['spotlight_date', 'gender_category']);
            $table->index(['gender_category', 'status', 'spotlight_date']);
        });

        Schema::create('spotlight_admin_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('admin_user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained('spotlight_bookings')->nullOnDelete();
            $table->string('event_type', 32);
            $table->text('reason')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['booking_id', 'created_at']);
        });

        if (Schema::hasColumn('users', 'is_featured')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex(['is_featured']);
                $table->dropColumn('is_featured');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('spotlight_bookings') && DB::table('spotlight_bookings')->exists()) {
            throw new RuntimeException('Featured Spotlight migration cannot be rolled back while booking history exists. Preserve financial history and deploy a forward migration instead.');
        }

        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'is_featured')) {
                $table->boolean('is_featured')->default(false)->index();
            }
        });
        DB::table('spotlight_legacy_featured_profiles')->orderBy('id')->get()->each(function ($row): void {
            DB::table('users')->where('id', $row->legacy_user_id)->update(['is_featured' => true]);
        });
        Schema::dropIfExists('spotlight_admin_events');
        Schema::dropIfExists('spotlight_slots');
        Schema::dropIfExists('spotlight_booking_dates');
        Schema::dropIfExists('spotlight_bookings');
        Schema::dropIfExists('spotlight_settings');
        Schema::dropIfExists('spotlight_legacy_featured_profiles');
    }
};
