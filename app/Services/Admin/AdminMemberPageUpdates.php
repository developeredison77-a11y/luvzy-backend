<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Events\MemberPageUpdated;

final class AdminMemberPageUpdates
{
    private const RESOURCES = ['home', 'presence', 'profiles'];

    public function broadcastForAccountTypes(?string $previousType, ?string $currentType): void
    {
        $audiences = [];
        foreach ([$previousType, $currentType] as $accountType) {
            $audience = match ($accountType) {
                'boy' => 'girl',
                'girl' => 'boy',
                default => null,
            };
            if ($audience !== null) {
                $audiences[$audience] = true;
            }
        }

        foreach (array_keys($audiences) as $audience) {
            event(new MemberPageUpdated(0, self::RESOURCES, $audience));
        }
    }
}
