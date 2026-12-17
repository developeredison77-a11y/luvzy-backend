<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_analytics_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 20);
            // razorpay: test|live, agora: project id, apitxt: ''.
            $table->string('scope', 40)->default('');
            // Razorpay and APITxT: IST day. Agora: UTC day as reported by Agora.
            $table->date('date');
            $table->string('metric', 80);
            $table->decimal('value', 20, 4);
            // seconds | paise | count | inr | usd | raw
            $table->string('unit', 16);
            // provider | app | estimate
            $table->string('source', 12);
            $table->json('meta')->nullable();
            $table->timestamp('synced_at');
            $table->timestamps();

            $table->unique(['provider', 'scope', 'date', 'metric'], 'analytics_snapshots_unique');
            $table->index(['provider', 'scope', 'metric', 'date'], 'analytics_snapshots_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_analytics_snapshots');
    }
};
