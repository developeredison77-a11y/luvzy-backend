<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `i18n` = {t: titleKey, m: messageKey, p: params} for system notifications written with fixed catalogue text, so
     * the inbox can show them in the reader's current language. Older rows and admin campaign rows keep NULL and are
     * shown exactly as stored (their `title` and `message` stay English). Additive: no default, no index, no backfill.
     */
    public function up(): void
    {
        if (Schema::hasColumn('user_notifications', 'i18n')) {
            return;
        }

        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->json('i18n')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('user_notifications', 'i18n')) {
            return;
        }

        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->dropColumn('i18n');
        });
    }
};
