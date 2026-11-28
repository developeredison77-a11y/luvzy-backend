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
        Schema::create('call_minute_reversals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('call_session_id')->constrained()->restrictOnDelete();
            $table->foreignId('host_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('minute');
            $table->unsignedBigInteger('coins');
            $table->unsignedBigInteger('host_paise');
            $table->unsignedBigInteger('receivable_paise')->default(0);
            $table->unsignedBigInteger('recovered_paise')->default(0);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['call_session_id', 'minute']);
            $table->index('host_user_id');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('call_minute_reversals') && DB::table('call_minute_reversals')->exists()) {
            throw new RuntimeException('Call reversal history must be retained.');
        }

        Schema::dropIfExists('call_minute_reversals');
    }
};
