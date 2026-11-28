<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Gives a new member a starting profile photo picked at random from the bundled sample set
 * (public/images/users/men for boys, public/images/users/women for girls). The picture is copied into the member's
 * own private folder, so it is served by the normal profile-photo route and replaced (and deleted) by their first
 * real upload. A missing folder or a copy failure never blocks registration.
 */
final class DefaultProfilePhotoService
{
    private const EXTENSIONS = ['webp', 'jpg', 'jpeg', 'png'];

    public function assign(User $user, string $accountType): void
    {
        if ($user->profile_image_path !== null) {
            return;
        }

        $folder = match (mb_strtolower(trim($accountType))) {
            'boy' => 'men',
            'girl' => 'women',
            default => null,
        };
        if ($folder === null) {
            return;
        }

        try {
            $files = array_values(array_filter(
                glob(public_path("images/users/{$folder}/*")) ?: [],
                fn (string $file): bool => is_file($file) && in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::EXTENSIONS, true),
            ));
            if ($files === []) {
                return;
            }

            $source = $files[random_int(0, count($files) - 1)];
            $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
            $path = 'user-profile-images/'.$user->getKey().'/default/'.Str::random(40).'.'.$extension;
            $stream = fopen($source, 'rb');
            if ($stream === false) {
                return;
            }
            try {
                if (! Storage::disk('local')->writeStream($path, $stream)) {
                    return;
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $user->forceFill(['profile_image_path' => $path])->save();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
