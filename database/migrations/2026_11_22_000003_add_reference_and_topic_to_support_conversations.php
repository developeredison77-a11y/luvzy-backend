<?php

declare(strict_types=1);

use App\Models\SupportConversation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contact requests get a public reference (SR-XXXXXXXX) used in member URLs and the member API instead of the row id,
 * and the topic the member picked on /contact-us. Existing requests get a reference; their topic stays empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_conversations', function (Blueprint $table): void {
            $table->string('reference', 11)->nullable()->after('id');
            $table->string('topic', 20)->nullable()->after('subject');
            $table->unique('reference', 'support_conversations_reference_unique');
        });

        DB::table('support_conversations')->whereNull('reference')->orderBy('id')->select('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('support_conversations')->where('id', $row->id)->update(['reference' => SupportConversation::newReference()]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('support_conversations', function (Blueprint $table): void {
            $table->dropUnique('support_conversations_reference_unique');
            $table->dropColumn(['reference', 'topic']);
        });
    }
};
