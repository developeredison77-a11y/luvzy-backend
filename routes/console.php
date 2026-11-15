<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('notifications:dispatch-campaigns')->everyMinute()->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Artisan::command('website-auth:prune-otp-challenges', function (): void {
    $deleted = DB::table('website_login_otp_challenges')->where('expires_at', '<', now()->subDay())->delete();
    $this->info("Removed {$deleted} expired website OTP challenges.");
})->purpose('Prune expired website OTP challenges');
Schedule::command('website-auth:prune-otp-challenges')->dailyAt('03:20')->withoutOverlapping();
Schedule::command('website:prune-expired-stories')->hourly()->withoutOverlapping();
