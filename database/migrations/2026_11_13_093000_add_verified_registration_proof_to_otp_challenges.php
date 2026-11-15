<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_login_otp_challenges', function (Blueprint $table): void {
            $table->timestamp('verified_at')->nullable()->after('consumed_at');
            $table->char('registration_token_hash', 64)->nullable()->after('verified_at');
            $table->unsignedTinyInteger('registration_attempts')->default(0)->after('registration_token_hash');
        });
    }

    public function down(): void
    {
        Schema::table('website_login_otp_challenges', function (Blueprint $table): void {
            $table->dropColumn(['verified_at', 'registration_token_hash', 'registration_attempts']);
        });
    }
};
