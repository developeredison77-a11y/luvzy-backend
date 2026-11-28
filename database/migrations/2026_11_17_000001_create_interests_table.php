<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('target_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'target_user_id'], 'interests_pair_unique');
            $table->index(['target_user_id', 'created_at'], 'interests_received_idx');
        });

        DB::table('user_interactions')
            ->where('type', 'interest')
            ->orderBy('id')
            ->chunk(500, function ($interactions): void {
                foreach ($interactions as $interaction) {
                    DB::table('interests')->insertOrIgnore([
                        'user_id' => $interaction->user_id,
                        'target_user_id' => $interaction->target_user_id,
                        'created_at' => $interaction->created_at,
                        'updated_at' => $interaction->updated_at,
                    ]);
                }
            });

        DB::table('user_interactions')->where('type', 'interest')->delete();
    }

    public function down(): void
    {
        DB::table('interests')->orderBy('id')->chunk(500, function ($interests): void {
            foreach ($interests as $interest) {
                DB::table('user_interactions')->insertOrIgnore([
                    'user_id' => $interest->user_id,
                    'target_user_id' => $interest->target_user_id,
                    'type' => 'interest',
                    'created_at' => $interest->created_at,
                    'updated_at' => $interest->updated_at,
                ]);
            }
        });

        Schema::dropIfExists('interests');
    }
};
