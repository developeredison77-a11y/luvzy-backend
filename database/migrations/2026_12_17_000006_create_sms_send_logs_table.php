<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per OTP SMS attempt. Never holds the OTP, the full phone number, the auth key or the provider's `mobile` field.
        Schema::create('sms_send_logs', function (Blueprint $table): void {
            $table->id();
            // apitxt | twilio
            $table->string('provider', 20);
            $table->string('purpose', 40)->nullable();
            $table->string('request_id', 100)->nullable();
            // HMAC fingerprint of the phone (App\Support\Auth\PhoneNumber::fingerprint).
            $table->char('phone_hash', 64);
            $table->char('phone_last4', 4)->nullable();
            // sent | failed
            $table->string('status', 12);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('provider_status', 40)->nullable();
            $table->string('provider_message', 200)->nullable();
            $table->decimal('cost', 10, 4)->nullable();
            $table->char('currency', 3)->nullable();
            // pending | delivered | failed | unknown; null when the send itself failed.
            $table->string('delivery_status', 12)->nullable();
            $table->string('delivery_raw_status', 40)->nullable();
            $table->string('delivery_description', 200)->nullable();
            $table->string('delivery_failed_reason', 200)->nullable();
            $table->timestamp('delivery_reported_at')->nullable();
            $table->timestamp('delivery_received_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'request_id']);
            $table->index('created_at');
            $table->index(['provider', 'created_at']);
            $table->index(['phone_hash', 'created_at']);
            $table->index(['delivery_status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_send_logs');
    }
};
