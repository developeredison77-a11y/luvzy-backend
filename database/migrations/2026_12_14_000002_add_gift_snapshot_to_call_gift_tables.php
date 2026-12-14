<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['call_gifts', 'call_gift_requests'];

    public function up(): void
    {
        // The gift as it was when the row was written: later catalog edits never change history. Rows from before the
        // catalog keep gift_id and gift_name null (shown as "Coins gift"); `coins` stays the charged amount.
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('gift_id')->nullable()->constrained('gifts')->restrictOnDelete();
                $table->string('gift_name', 80)->nullable();
                $table->string('gift_image_path', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('gift_id');
                $table->dropColumn(['gift_name', 'gift_image_path']);
            });
        }
    }
};
