<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('host_call_plan_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('chat_low_message_warning_threshold')->default(3);
        });

        Schema::create('chat_conversations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('boy_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('girl_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['boy_user_id', 'girl_user_id'], 'chat_conversations_pair_unique');
            $table->index(['boy_user_id', 'updated_at']);
            $table->index(['girl_user_id', 'updated_at']);
        });

        Schema::create('chat_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->text('body');
            $table->string('idempotency_key', 64);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['conversation_id', 'sender_id', 'idempotency_key'], 'chat_messages_idempotency_unique');
            $table->index(['conversation_id', 'id']);
            $table->index(['recipient_id', 'read_at', 'conversation_id'], 'chat_messages_unread_idx');
        });

        Schema::create('chat_message_allowance_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->foreignId('host_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('host_call_plan_id')->nullable()->constrained('host_call_plans')->nullOnDelete();
            $table->foreignId('wallet_ledger_entry_id')->nullable()->constrained('wallet_ledger_entries')->restrictOnDelete();
            $table->string('grant_type', 16);
            $table->string('plan_name_snapshot', 120);
            $table->json('plan_snapshot');
            $table->unsignedInteger('messages_granted');
            $table->unsignedInteger('messages_used')->default(0);
            $table->unsignedBigInteger('coins_charged')->default(0);
            $table->string('idempotency_key', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['conversation_id', 'idempotency_key'], 'chat_allowance_idempotency_unique');
            $table->index(['conversation_id', 'messages_used', 'messages_granted'], 'chat_allowance_remaining_idx');
            $table->index(['host_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_message_allowance_grants');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_conversations');
        Schema::table('host_call_plan_settings', function (Blueprint $table): void {
            $table->dropColumn('chat_low_message_warning_threshold');
        });
    }
};
