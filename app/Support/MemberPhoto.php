<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * One place that builds and serves member photo URLs.
 *
 * Every photo URL carries `?v=` derived from the approved image's path (each approved upload has its own file), so
 * approving a new photo changes the URL everywhere at once and no browser, app image cache or CDN keeps the old
 * picture. A request whose `v` matches the current photo may be cached for a year; any other request revalidates.
 */
final class MemberPhoto
{
    /** Short stable version of the stored image path, or null when there is no photo. */
    public static function version(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return substr(hash_hmac('sha256', $path, (string) config('app.key')), 0, 12);
    }

    /** URL of a named photo route for [user]'s current approved photo, with the version appended. */
    public static function route(string $name, ?User $user, array $parameters = []): ?string
    {
        $version = self::version($user?->profile_image_path);
        if ($version === null) {
            return null;
        }

        return route($name, $parameters + ['v' => $version]);
    }

    /** `api.website.home.profile-photo` URL of [user], or null without an approved photo. */
    public static function url(?User $user): ?string
    {
        return $user === null ? null : self::route('api.website.home.profile-photo', $user, ['user' => $user->getKey()]);
    }

    /**
     * Stream [path] with revalidation headers: immutable when the request's `v` is the current version, otherwise
     * `no-cache` (always revalidated through the ETag). Always private; a photo is never cacheable by shared caches.
     *
     * @param  array<string,string>  $extraHeaders
     */
    public static function response(Request $request, string $path, array $extraHeaders = []): Response
    {
        $version = self::version($path);
        $current = $version !== null && hash_equals($version, (string) $request->query('v', ''));
        $disk = Storage::disk('local');

        // `?size=card|thumb` serves a small WebP copy when one can be made; anything else, or a failure, serves the original.
        $variant = MemberPhotoVariants::normalize($request->query('size'));
        $variantPath = $variant === null ? null : MemberPhotoVariants::ensure($path, $variant);
        $servePath = $variantPath ?? $path;
        $validator = $variantPath === null ? (string) $version : $version.'-'.$variant;

        $headers = $extraHeaders + [
            'Cache-Control' => $current ? 'private, max-age=31536000, immutable' : 'private, no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($variantPath !== null) {
            $headers['Content-Type'] = 'image/webp';
        }
        $modified = DateTimeImmutable::createFromFormat('U', (string) $disk->lastModified($servePath)) ?: null;

        // A matching validator is answered with a body-less 304 (a streamed response cannot be turned into one).
        $probe = new Response('', 200, $headers);
        $probe->setEtag($validator);
        $probe->setLastModified($modified);
        if ($probe->isNotModified($request)) {
            return $probe;
        }

        $response = $disk->response($servePath, null, $headers, 'inline');
        $response->setEtag($validator);
        $response->setLastModified($modified);

        return $response;
    }
}
