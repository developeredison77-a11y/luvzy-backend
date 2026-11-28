<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_number')->default(0)->index();
        });

        $orderedIds = DB::table('users')->orderByDesc('created_at')->orderByDesc('id')->pluck('id')->all();

        foreach (array_chunk($orderedIds, 500, true) as $chunk) {
            $case = 'CASE id '.collect($chunk)
                ->map(static fn (int|string $id, int $offset): string => 'WHEN '.(int) $id.' THEN '.($offset + 1))
                ->implode(' ').' END';

            DB::table('users')->whereIn('id', $chunk)->update(['order_number' => DB::raw($case)]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['order_number']);
            $table->dropColumn('order_number');
        });
    }
};
