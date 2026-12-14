<?php

declare(strict_types=1);

namespace App\Services\Spotlight;

use App\Events\MemberPageUpdated;
use Throwable;

/**
 * Tells open member apps that who is featured may have changed. A booking in one gender category is shown to the
 * opposite role (boys' bookings appear on girls' homes and the reverse), so the opposite-role audience is told to refetch.
 * Never fails the caller: a broadcast problem is reported, not thrown.
 */
final class SpotlightAudienceNotifier
{
    /** @param list<string> $resources */
    public function announce(string $category, array $resources = ['spotlight']): void
    {
        $audience = $this->audienceFor($category);
        if ($audience === null) {
            return;
        }
        try {
            event(new MemberPageUpdated(0, $resources, $audience));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Both audiences (admin settings change). @param list<string> $resources */
    public function announceBoth(array $resources = ['spotlight']): void
    {
        foreach (['boy', 'girl'] as $category) {
            $this->announce($category, $resources);
        }
    }

    /** The booked person's own channel (their page changes too). @param list<string> $resources */
    public function announceOwner(int $userId, array $resources): void
    {
        try {
            event(new MemberPageUpdated($userId, $resources));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function audienceFor(string $category): ?string
    {
        return match ($category) {
            'boy' => 'girl',
            'girl' => 'boy',
            default => null,
        };
    }
}
