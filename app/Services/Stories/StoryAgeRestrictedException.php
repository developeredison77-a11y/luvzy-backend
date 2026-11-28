<?php

declare(strict_types=1);

namespace App\Services\Stories;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Shown when a member who may not use stories (a saved date of birth under 18) tries to see or share them.
 * Renders {"message": <localized text>, "code": "stories_age_restricted"} with HTTP 403, so clients match on the code.
 */
final class StoryAgeRestrictedException extends HttpException
{
    public const CODE = 'stories_age_restricted';

    public function __construct()
    {
        parent::__construct(403, __('errors.stories.age_restricted'));
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => self::CODE], 403);
    }
}
