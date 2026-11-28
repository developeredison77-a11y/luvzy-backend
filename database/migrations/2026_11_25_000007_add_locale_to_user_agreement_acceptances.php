<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which language of the agreement the member was shown when accepting: the rendered locale and the published
 * translation version of that language. Both are nullable (older acceptances and clients that do not send them).
 * No foreign key on purpose: this is consent evidence and must survive any later change to the language tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_agreement_acceptances')) {
            return;
        }

        Schema::table('user_agreement_acceptances', function (Blueprint $table): void {
            if (! Schema::hasColumn('user_agreement_acceptances', 'locale')) {
                $table->string('locale', 20)->nullable()->after('channel');
            }
            if (! Schema::hasColumn('user_agreement_acceptances', 'translation_version')) {
                $table->unsignedInteger('translation_version')->nullable()->after('locale');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('user_agreement_acceptances')) {
            return;
        }

        $columns = array_values(array_filter(
            ['locale', 'translation_version'],
            static fn (string $column): bool => Schema::hasColumn('user_agreement_acceptances', $column),
        ));
        if ($columns !== [] && DB::table('user_agreement_acceptances')->where(function ($query) use ($columns): void {
            foreach ($columns as $column) {
                $query->orWhereNotNull($column);
            }
        })->exists()) {
            throw new RuntimeException('Agreement acceptances record the language shown. Export and archive them before rolling back this migration.');
        }

        Schema::table('user_agreement_acceptances', function (Blueprint $table) use ($columns): void {
            foreach (array_reverse($columns) as $column) {
                $table->dropColumn($column);
            }
        });
    }
};
