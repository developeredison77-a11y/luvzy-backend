<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SpotlightSetting;
use App\Services\Spotlight\SpotlightAudienceNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class AnnounceSpotlightDay extends Command
{
    private const CACHE_KEY = 'spotlight:announced-day';

    protected $signature = 'spotlight:announce-day';

    protected $description = 'When the Spotlight day rolls over, tell the members whose Featured section changes';

    public function handle(SpotlightAudienceNotifier $notifier): int
    {
        $timezone = SpotlightSetting::query()->value('timezone') ?: 'UTC';
        $today = now($timezone)->toDateString();
        $last = Cache::get(self::CACHE_KEY);
        if ($last === $today) {
            return self::SUCCESS;
        }
        // First run only records the day: there is nothing earlier to compare with.
        if (! is_string($last)) {
            Cache::forever(self::CACHE_KEY, $today);

            return self::SUCCESS;
        }

        $yesterday = now($timezone)->subDay()->toDateString();
        $categories = DB::table('spotlight_booking_dates')
            ->join('spotlight_bookings', 'spotlight_bookings.id', '=', 'spotlight_booking_dates.booking_id')
            ->where('spotlight_bookings.status', 'confirmed')
            ->where(fn ($days) => $days->whereDate('spotlight_booking_dates.spotlight_date', $today)->orWhereDate('spotlight_booking_dates.spotlight_date', $yesterday))
            ->distinct()->pluck('spotlight_bookings.gender_category');
        foreach ($categories as $category) {
            $notifier->announce((string) $category);
        }
        // Recorded only after the query and the announcements, so a failed run is retried next minute.
        Cache::forever(self::CACHE_KEY, $today);
        $this->info('Announced the Spotlight day change for '.$categories->count().' categories.');

        return self::SUCCESS;
    }
}
