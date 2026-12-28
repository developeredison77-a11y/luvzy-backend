<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_reregistration_blocks', function (Blueprint $table): void {
            $table->id();
            $table->char('phone_hash', 64);
            $table->foreignId('account_deletion_id')->nullable()->constrained('account_deletions')->nullOnDelete();
            $table->string('reason', 32);
            $table->dateTime('blocked_until');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['phone_hash', 'blocked_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_reregistration_blocks');
    }
};
