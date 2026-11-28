<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Story;

final class StoryRejected
{
    public function __construct(public readonly Story $story) {}
}
