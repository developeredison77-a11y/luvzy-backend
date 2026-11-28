<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'languages', 'translation_groups', 'translation_keys', 'translation_values',
        'translation_value_revisions', 'translation_versions', 'translation_version_groups',
        'user_language_preferences',
    ];

    public function up(): void
    {
        // A private, per-environment export is required before any destructive schema change.
        $dir = storage_path('app/private/localization-backups');
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Unable to create localization backup directory.');
        }
        $path = $dir.'/before-english-only-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(4)).'.jsonl';
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Unable to create localization backup.');
        }
        try {
            foreach (self::TABLES as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                foreach (DB::table($table)->cursor() as $row) {
                    $line = json_encode(['table' => $table, 'row' => $row], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
                    if (fwrite($handle, $line) !== strlen($line)) {
                        throw new RuntimeException('Localization backup write failed.');
                    }
                }
            }
            if (Schema::hasTable('user_notifications') && Schema::hasColumn('user_notifications', 'i18n')) {
                foreach (DB::table('user_notifications')->whereNotNull('i18n')->cursor() as $row) {
                    $line = json_encode(['table' => 'user_notifications', 'row' => $row], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
                    if (fwrite($handle, $line) !== strlen($line)) {
                        throw new RuntimeException('Localization backup write failed.');
                    }
                }
            }
            if (! fflush($handle)) {
                throw new RuntimeException('Localization backup flush failed.');
            }
        } finally {
            fclose($handle);
        }
        if (! is_file($path) || filesize($path) === false || hash_file('sha256', $path) === false) {
            throw new RuntimeException('Localization backup verification failed.');
        }

        // Existing notifications already store English title/message. Their optional language keys can go.
        if (Schema::hasTable('user_notifications') && Schema::hasColumn('user_notifications', 'i18n')) {
            Schema::table('user_notifications', fn (Blueprint $table) => $table->dropColumn('i18n'));
        }
        foreach (['translation_value_revisions', 'translation_version_groups', 'translation_values',
            'translation_versions', 'translation_keys', 'user_language_preferences', 'translation_groups', 'languages'] as $table) {
            Schema::dropIfExists($table);
        }
        if (Schema::hasTable('admin_permissions')) {
            $ids = DB::table('admin_permissions')->whereIn('slug', [
                'languages.view', 'languages.manage', 'translations.edit', 'translations.review',
                'translations.legal.review', 'translations.publish',
            ])->pluck('id');
            if (Schema::hasTable('admin_permission_role')) {
                DB::table('admin_permission_role')->whereIn('admin_permission_id', $ids)->delete();
            }
            DB::table('admin_permissions')->whereIn('id', $ids)->delete();
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore localization data only from the private JSONL backup and an approved recovery plan.');
    }
};
