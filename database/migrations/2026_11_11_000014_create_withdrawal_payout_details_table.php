<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('withdrawal_payout_details')) {
            return;
        }

        Schema::create('withdrawal_payout_details', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('withdrawal_request_id')->unique()->constrained()->restrictOnDelete();
            $table->text('account_holder_name');
            $table->text('bank_name');
            $table->text('account_number');
            $table->text('ifsc_code');
            $table->boolean('is_demo')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('withdrawal_payout_details') && DB::table('withdrawal_payout_details')->exists()) {
            throw new RuntimeException('Cannot roll back payout details while withdrawal records reference them.');
        }

        Schema::dropIfExists('withdrawal_payout_details');
    }
};
