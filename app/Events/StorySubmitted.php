<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Story;

final class StorySubmitted
{
    public function __construct(public readonly Story $story) {}
}
