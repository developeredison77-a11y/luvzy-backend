<?php

declare(strict_types=1);

return [
    'ffprobe_binary' => env('STORIES_FFPROBE_BINARY'),

    // Used to strip metadata from uploaded videos. Defaults to the ffmpeg next to ffprobe, then PATH.
    'ffmpeg_binary' => env('STORIES_FFMPEG_BINARY'),

    // A story reported by this many distinct members is hidden automatically until an admin reviews it
    // (instant publishing safety net). 0 disables the automatic hide.
    'auto_hide_report_threshold' => (int) env('STORIES_AUTO_HIDE_REPORT_THRESHOLD', 3),
];
