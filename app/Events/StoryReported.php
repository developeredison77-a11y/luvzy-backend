<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Story;
use App\Models\StoryReport;

final class StoryReported
{
    public function __construct(public readonly Story $story, public readonly StoryReport $report) {}
}
