<?php

declare(strict_types=1);

use App\Services\Localization\LocalizationCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Remove retired locales after a private, restorable export of their translation and preference rows. */
return new class extends Migration
{
    private const SUPPORTED = ['en', 'ml', 'ta', 'te', 'kn'];

    public function up(): void
    {
        DB::transaction(function (): void {
            $retired = DB::table('languages')->whereNotIn('code', self::SUPPORTED)
                ->orderBy('id')->lockForUpdate()->get();
            $ids = $retired->pluck('id')->all();
            $englishId = DB::table('languages')->where('code', 'en')->value('id');
            if ($englishId === null) {
                throw new RuntimeException('English fallback is missing; no languages were removed.');
            }

            if ($ids !== []) {
                $this->backup($ids);

                $valueIds = DB::table('translation_values')->whereIn('language_id', $ids)->select('id');
                $versionIds = DB::table('translation_versions')->whereIn('language_id', $ids)->select('id');
                DB::table('user_language_preferences')->whereIn('language_id', $ids)
                    ->update(['language_id' => $englishId, 'updated_at' => now()]);
                DB::table('translation_value_revisions')->whereIn('translation_value_id', $valueIds)->delete();
                DB::table('translation_version_groups')->whereIn('translation_version_id', $versionIds)->delete();
                DB::table('translation_values')->whereIn('language_id', $ids)->delete();
                DB::table('translation_versions')->whereIn('language_id', $ids)->delete();
                DB::table('languages')->whereIn('id', $ids)->delete();
            }

            foreach (self::SUPPORTED as $index => $code) {
                DB::table('languages')->where('code', $code)->update([
                    'display_order' => $index + 1, 'is_archived' => false, 'updated_at' => now(),
                ]);
            }
            app(LocalizationCache::class)->flushAfterCommit();
        }, 3);
    }

    public function down(): void
    {
        // Restoring retired languages requires the private export and an explicit data-recovery procedure.
    }

    /** @param list<int> $ids */
    private function backup(array $ids): void
    {
        $directory = storage_path('app/private/localization');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create the private language backup directory.');
        }
        $name = 'retired-languages-'.now()->utc()->format('Ymd-His').'-'.bin2hex(random_bytes(4)).'.jsonl';
        $path = $directory.DIRECTORY_SEPARATOR.$name;
        $temporary = $path.'.tmp';
        $stream = fopen($temporary, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Unable to create the private language backup.');
        }
        chmod($temporary, 0600);

        try {
            $this->write($stream, ['type' => 'manifest', 'supported' => self::SUPPORTED, 'created_at' => now()->toIso8601String()]);
            $values = fn (): Builder => DB::table('translation_values')->whereIn('language_id', $ids);
            $versions = fn (): Builder => DB::table('translation_versions')->whereIn('language_id', $ids);
            $queries = [
                'languages' => DB::table('languages')->whereIn('id', $ids),
                'user_language_preferences' => DB::table('user_language_preferences')->whereIn('language_id', $ids),
                'translation_values' => $values(),
                'translation_value_revisions' => DB::table('translation_value_revisions')
                    ->whereIn('translation_value_id', $values()->select('id')),
                'translation_versions' => $versions(),
                'translation_version_groups' => DB::table('translation_version_groups')
                    ->whereIn('translation_version_id', $versions()->select('id')),
            ];
            $counts = [];
            foreach ($queries as $table => $query) {
                $counts[$table] = 0;
                foreach ($query->orderBy('id')->cursor() as $row) {
                    $this->write($stream, ['type' => $table, 'row' => $row]);
                    $counts[$table]++;
                }
            }
            $this->write($stream, ['type' => 'complete', 'counts' => $counts]);
            if (! fflush($stream)) {
                throw new RuntimeException('Unable to flush the private language backup.');
            }
            if (! fclose($stream)) {
                throw new RuntimeException('Unable to close the private language backup.');
            }
            if (! rename($temporary, $path)) {
                throw new RuntimeException('Unable to finalize the private language backup.');
            }
        } catch (Throwable $exception) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            @unlink($temporary);
            throw $exception;
        }
    }

    /** @param resource $stream */
    private function write($stream, array $record): void
    {
        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        if (fwrite($stream, $line) !== strlen($line)) {
            throw new RuntimeException('Unable to write the private language backup.');
        }
    }
};
