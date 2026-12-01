<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coin_purchases', function (Blueprint $table): void {
            // Razorpay account mode (test|live) and client platform (website|android|ios) the order was created on.
            $table->string('mode', 8)->nullable()->index();
            $table->string('platform', 16)->nullable();
            // Google Play alternative billing: the token from the app, the external transaction id and the report state.
            $table->text('play_external_transaction_token')->nullable();
            $table->string('play_external_transaction_id', 63)->nullable()->unique();
            $table->string('play_report_status', 16)->nullable()->index();
            $table->timestamp('play_reported_at')->nullable();
            $table->unsignedSmallInteger('play_report_attempts')->default(0);
            $table->string('play_report_error', 255)->nullable();
            // Reconciliation of unpaid orders against Razorpay.
            $table->timestamp('reconciled_at')->nullable();
            $table->unsignedInteger('reconcile_attempts')->default(0);
            $table->index(['status', 'created_at']);
        });

        Schema::table('payment_webhook_events', function (Blueprint $table): void {
            $table->foreignId('coin_purchase_id')->nullable()->constrained('coin_purchases')->nullOnDelete();
            $table->string('order_id', 64)->nullable()->index();
            $table->string('payment_id', 64)->nullable()->index();
            $table->string('refund_id', 64)->nullable();
            // sha256 of the signed raw body: the same body redelivered under a new event id header is one event.
            $table->char('body_sha256', 64)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 255)->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->index('processed_at');
            // Unique per provider: a concurrent redelivery under a new event id cannot insert a second row (NULLs repeat).
            $table->unique(['provider', 'body_sha256']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_webhook_events', function (Blueprint $table): void {
            $table->dropForeign(['coin_purchase_id']);
            $table->dropIndex(['order_id']);
            $table->dropIndex(['payment_id']);
            $table->dropIndex(['processed_at']);
            $table->dropUnique(['provider', 'body_sha256']);
            $table->dropColumn(['coin_purchase_id', 'order_id', 'payment_id', 'refund_id', 'body_sha256', 'attempts', 'last_error', 'failed_at']);
        });

        Schema::table('coin_purchases', function (Blueprint $table): void {
            $table->dropIndex(['status', 'created_at']);
            $table->dropIndex(['mode']);
            $table->dropUnique(['play_external_transaction_id']);
            $table->dropIndex(['play_report_status']);
            $table->dropColumn([
                'mode', 'platform', 'play_external_transaction_token', 'play_external_transaction_id', 'play_report_status',
                'play_reported_at', 'play_report_attempts', 'play_report_error', 'reconciled_at', 'reconcile_attempts',
            ]);
        });
    }
};
