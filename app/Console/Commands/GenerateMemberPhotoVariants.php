<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Support\MemberPhotoVariants;
use Illuminate\Console\Command;

/**
 * Pre-generates the small WebP variants (`card`, `thumb`) of every member's current profile photo, so the first list
 * load after a deploy does not pay for generation. Safe to repeat: existing variants are kept unless --force.
 */
final class GenerateMemberPhotoVariants extends Command
{
    protected $signature = 'member-photos:variants {--force : Regenerate variants that already exist}';

    protected $description = 'Pre-generate small WebP variants (card, thumb) for member profile photos';

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $counts = [MemberPhotoVariants::CREATED => 0, MemberPhotoVariants::EXISTS => 0, MemberPhotoVariants::ORIGINAL => 0, MemberPhotoVariants::FAILED => 0];
        $photos = 0;

        User::query()->whereNotNull('profile_image_path')->where('profile_image_path', '!=', '')
            ->chunkById(200, function ($users) use ($force, &$counts, &$photos): void {
                foreach ($users as $user) {
                    $photos++;
                    foreach (array_keys(MemberPhotoVariants::WIDTHS) as $variant) {
                        $counts[MemberPhotoVariants::build((string) $user->profile_image_path, $variant, $force)]++;
                    }
                }
            });

        $this->info("{$photos} photos: {$counts[MemberPhotoVariants::CREATED]} variants created, {$counts[MemberPhotoVariants::EXISTS]} already existed, {$counts[MemberPhotoVariants::ORIGINAL]} skipped (original already small), {$counts[MemberPhotoVariants::FAILED]} failed.");

        return self::SUCCESS;
    }
}
