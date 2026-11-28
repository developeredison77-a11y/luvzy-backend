<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contact requests: a member writes to the LUVZY team from /contact-us (subject + message) and the request becomes a
 * chat answered from the admin "Contact Requests" module. A member can have several requests. Adds the
 * `support.manage` admin permission for Super Admin and Customer Support.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_conversations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('subject', 120);
            $table->string('status', 20)->default('open')->index();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('support_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('sender_type', 10);
            $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->text('body');
            // When the other side (the member for team replies, the team for member messages) read it.
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['support_conversation_id', 'id'], 'support_messages_thread_index');
            // Unread counts per chat and across all chats (admin menu badge).
            $table->index(['sender_type', 'read_at', 'support_conversation_id'], 'support_messages_unread_index');
        });

        $now = now();
        DB::table('admin_permissions')->updateOrInsert(
            ['slug' => 'support.manage'],
            ['name' => 'Manage contact requests', 'module' => 'support', 'created_at' => $now, 'updated_at' => $now],
        );
        $permissionId = DB::table('admin_permissions')->where('slug', 'support.manage')->value('id');
        foreach (DB::table('admin_roles')->whereIn('slug', ['super-admin', 'customer-support'])->pluck('id') as $roleId) {
            DB::table('admin_permission_role')->insertOrIgnore([
                'admin_permission_id' => $permissionId, 'admin_role_id' => $roleId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_conversations');
        $permissionId = DB::table('admin_permissions')->where('slug', 'support.manage')->value('id');
        if ($permissionId !== null) {
            DB::table('admin_permission_role')->where('admin_permission_id', $permissionId)->delete();
            DB::table('admin_permissions')->where('id', $permissionId)->delete();
        }
    }
};
