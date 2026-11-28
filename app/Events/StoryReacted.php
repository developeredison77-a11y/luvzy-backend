<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Story;
use App\Models\User;

final class StoryReacted
{
    public function __construct(public readonly Story $story, public readonly User $user, public readonly ?string $reaction) {}
}
