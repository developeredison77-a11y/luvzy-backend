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
            // Who reported the stored failure: `gateway` (Razorpay / order creation) or `member` (client-reported).
            $table->string('failure_source', 16)->nullable()->after('failure_reason');
            // Extra Razorpay payment ids seen for an order that was already credited by another payment (manual refund review).
            $table->json('duplicate_payment_ids')->nullable()->after('applied_refund_ids');
            // Latest chargeback state from the payment.dispute.* webhooks. Informational only: no coin or earnings movement.
            $table->string('dispute_id', 64)->nullable()->after('duplicate_payment_ids');
            $table->string('dispute_status', 24)->nullable()->after('dispute_id');
            $table->timestamp('disputed_at')->nullable()->after('dispute_status');
        });
    }

    public function down(): void
    {
        Schema::table('coin_purchases', function (Blueprint $table): void {
            $table->dropColumn(['failure_source', 'duplicate_payment_ids', 'dispute_id', 'dispute_status', 'disputed_at']);
        });
    }
};
