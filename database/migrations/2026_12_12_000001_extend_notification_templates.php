<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'notification_templates';

    private const UNIQUE_KEY = 'notification_templates_key_unique';

    /** @return array<string, Closure(Blueprint): mixed> column => definition, each added only when missing */
    private function columns(): array
    {
        return [
            'key' => fn (Blueprint $t) => $t->string('key', 64)->nullable(),
            'category' => fn (Blueprint $t) => $t->string('category', 24)->default('custom'),
            'kind' => fn (Blueprint $t) => $t->string('kind', 16)->default('campaign'),
            'purpose' => fn (Blueprint $t) => $t->string('purpose', 16)->default('promotional'),
            'enabled' => fn (Blueprint $t) => $t->boolean('enabled')->default(true),
            'boys_enabled' => fn (Blueprint $t) => $t->boolean('boys_enabled')->default(true),
            'girls_enabled' => fn (Blueprint $t) => $t->boolean('girls_enabled')->default(true),
            'title_boys' => fn (Blueprint $t) => $t->string('title_boys', 160)->nullable(),
            'message_boys' => fn (Blueprint $t) => $t->text('message_boys')->nullable(),
            'title_girls' => fn (Blueprint $t) => $t->string('title_girls', 160)->nullable(),
            'message_girls' => fn (Blueprint $t) => $t->text('message_girls')->nullable(),
            'image_path' => fn (Blueprint $t) => $t->string('image_path', 255)->nullable(),
            'deep_link' => fn (Blueprint $t) => $t->string('deep_link', 160)->nullable(),
            'placeholders' => fn (Blueprint $t) => $t->json('placeholders')->nullable(),
            'sort_order' => fn (Blueprint $t) => $t->unsignedSmallInteger('sort_order')->default(0),
            'deleted_at' => fn (Blueprint $t) => $t->softDeletes(),
        ];
    }

    public function up(): void
    {
        $added = [];
        foreach ($this->columns() as $column => $define) {
            if (! Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $define($table));
                $added[] = $column;
            }
        }

        if (in_array('key', $added, true) && ! Schema::hasIndex(self::TABLE, self::UNIQUE_KEY)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->unique('key', self::UNIQUE_KEY));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex(self::TABLE, self::UNIQUE_KEY)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropUnique(self::UNIQUE_KEY));
        }
        $existing = array_values(array_filter(array_keys($this->columns()), fn (string $column): bool => Schema::hasColumn(self::TABLE, $column)));
        if ($existing !== []) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn($existing));
        }
    }
};
