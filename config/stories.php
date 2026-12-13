<?php

declare(strict_types=1);

return [
    'ffprobe_binary' => env('STORIES_FFPROBE_BINARY'),

    // Used to strip metadata from uploaded videos. Defaults to the ffmpeg next to ffprobe, then PATH.
    'ffmpeg_binary' => env('STORIES_FFMPEG_BINARY'),

    // A story reported by this many distinct members is hidden automatically until an admin reviews it
    // (a safety net for stories that are already live). 0 disables the automatic hide.
    'auto_hide_report_threshold' => (int) env('STORIES_AUTO_HIDE_REPORT_THRESHOLD', 3),

    // Every new story waits for an admin. A story nobody reviewed within this many days is rejected automatically
    // (system reason, the owner is told). 0 keeps pending stories until an admin decides.
    'pending_max_age_days' => (int) env('STORIES_PENDING_MAX_AGE_DAYS', 7),

    // A rejected story is deleted for good (row, media, history) this many days after it was rejected.
    // The admin audit record stays, including "stories.auto_rejected" for stories the system rejected.
    // 0 keeps rejected stories.
    'rejected_retention_days' => (int) env('STORIES_REJECTED_RETENTION_DAYS', 30),

    // The owner sees the rejection reason only for stories rejected on or after this UTC moment. Earlier rejections
    // (before the owner-visible reason feature) may hold internal admin notes, so their reason stays private.
    'rejection_reason_visible_from' => env('STORIES_REJECTION_REASON_VISIBLE_FROM', '2026-12-13 00:00:00'),
];
