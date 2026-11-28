<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only record of a member accepting a versioned legal document (the Host Terms & Conditions today).
     * No backfill: nobody counts as having accepted until a row exists for the current version.
     */
    public function up(): void
    {
        if (Schema::hasTable('user_agreement_acceptances')) {
            return;
        }

        Schema::create('user_agreement_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('agreement', 40);
            $table->string('version', 40);
            $table->char('document_sha256', 64)->nullable();
            $table->timestamp('accepted_at');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('channel', 10);
            $table->timestamps();
            $table->unique(['user_id', 'agreement', 'version'], 'user_agreements_user_agreement_version_unique');
            $table->index(['agreement', 'version'], 'user_agreements_agreement_version_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('user_agreement_acceptances')->exists()) {
            throw new RuntimeException('Agreement acceptances are consent evidence. Export and archive them before rolling back this migration.');
        }

        Schema::dropIfExists('user_agreement_acceptances');
    }
};
