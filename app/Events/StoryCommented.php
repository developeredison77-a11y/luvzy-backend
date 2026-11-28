<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Story;
use App\Models\StoryComment;

final class StoryCommented
{
    public function __construct(public readonly Story $story, public readonly StoryComment $comment) {}
}
