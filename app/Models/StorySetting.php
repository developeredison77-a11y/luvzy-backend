<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class StorySetting extends Model
{
    protected $fillable = [
        'enabled',
        'media_review_required',
        'expiration_days',
        'max_image_size_kb',
        'max_video_size_kb',
        'max_video_duration_seconds',
        'daily_submission_limit',
        'comments_enabled',
        'reactions_enabled',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'media_review_required' => 'boolean',
            'expiration_days' => 'integer',
            'max_image_size_kb' => 'integer',
            'max_video_size_kb' => 'integer',
            'max_video_duration_seconds' => 'integer',
            'daily_submission_limit' => 'integer',
            'comments_enabled' => 'boolean',
            'reactions_enabled' => 'boolean',
        ];
    }

    public static function current(): self
    {
        return self::query()->firstOrCreate([], [
            'enabled' => true,
            'media_review_required' => true,
            'expiration_days' => 1,
            'max_image_size_kb' => 10240,
            'max_video_size_kb' => 40960,
            'max_video_duration_seconds' => 60,
            'daily_submission_limit' => 5,
            'comments_enabled' => true,
            'reactions_enabled' => true,
        ]);
    }
}
