<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CoinPackage;
use App\Services\Admin\AdminAuditService;
use App\Support\CoinPackageImage;
use App\Support\ImageNormalizer;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * One-off for deployments: coin package images uploaded before standardization (jpg photos on a flat background) are run
 * through ImageNormalizer (transparent, 640x480) and stored under a new random name, so the URL changes and no client
 * keeps a cached old picture. Already normalized files are skipped, so the command can be repeated safely. Originals move to
 * coin-packages/{id}/originals/ (kept, never deleted).
 */
final class NormalizeCoinPackageImages extends Command
{
    protected $signature = 'coin-packages:normalize-images {--dry-run : Only report what would change; nothing is written}';

    protected $description = 'Make stored coin package images transparent and standard 640x480 (idempotent)';

    public function handle(AdminAuditService $audit): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $disk = Storage::disk('public');
        $changed = $skipped = $failed = 0;

        CoinPackage::query()->whereNotNull('image_path')->orderBy('id')->each(function (CoinPackage $package) use ($audit, $dryRun, $disk, &$changed, &$skipped, &$failed): void {
            $path = (string) $package->image_path;
            if (preg_match(CoinPackageImage::PATTERN, $path) !== 1 || ! $disk->exists($path)) {
                $failed++;
                $this->warn("Package {$package->id}: image {$path} is missing or not a managed path; left untouched.");

                return;
            }

            $bytes = (string) $disk->get($path);
            if (ImageNormalizer::isNormalized($bytes)) {
                $skipped++;

                return;
            }

            try {
                $normalized = ImageNormalizer::normalize($bytes);
            } catch (Throwable $e) {
                $failed++;
                $this->warn("Package {$package->id}: {$path} could not be normalized ({$e->getMessage()}); left untouched.");

                return;
            }

            if ($dryRun) {
                $changed++;
                $this->line(sprintf('Package %d: would rewrite %s (%d KB) as %s (%d KB).', $package->id, $path, strlen($bytes) / 1024, $normalized['extension'], strlen($normalized['bytes']) / 1024));

                return;
            }

            $stored = null;
            try {
                $stored = CoinPackageImage::put($package->id, $normalized);
                $swapped = DB::transaction(function () use ($package, $path, $stored, $audit): bool {
                    $locked = CoinPackage::query()->lockForUpdate()->find($package->getKey());
                    // Changed by an admin while this ran: theirs wins, the new file has no owner.
                    if ($locked === null || $locked->image_path !== $path) {
                        return false;
                    }
                    $locked->forceFill(['image_path' => $stored])->save();
                    $audit->record(
                        Request::create('/', 'GET', server: ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'artisan coin-packages:normalize-images']),
                        'coin_packages.image_normalized',
                        'succeeded',
                        null,
                        CoinPackage::class,
                        $locked->id,
                        'Image made transparent and standardized by the server command line.',
                        ['image_path' => $path],
                        ['image_path' => $stored],
                    );

                    return true;
                });
            } catch (Throwable $e) {
                CoinPackageImage::delete($stored);
                $failed++;
                Log::warning('coin-packages:normalize-images failed', ['package_id' => $package->id, 'error' => $e->getMessage()]);
                $this->warn("Package {$package->id}: the image could not be rewritten; the old image was kept.");

                return;
            }

            if (! $swapped) {
                CoinPackageImage::delete($stored);
                $skipped++;

                return;
            }
            // The original is archived, not deleted, so the change can be undone. The archive path has an extra segment, so
            // CoinPackageImage::PATTERN (and so every delete()) can never match it.
            $archive = dirname($path).'/originals/'.basename($path);
            if (! $disk->move($path, $archive)) {
                Log::warning('coin-packages:normalize-images could not archive the original', ['package_id' => $package->id, 'path' => $path]);
                $this->warn("Package {$package->id}: the original {$path} could not be moved to {$archive}; it stays in place.");
            }
            $changed++;
        });

        $this->components->info(($dryRun ? 'Dry run: ' : '')."{$changed} ".($dryRun ? 'would change' : 'changed').", {$skipped} skipped, {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
