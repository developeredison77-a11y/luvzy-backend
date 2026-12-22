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
Schedule::command('calls:sweep')->everyMinute()->withoutOverlapping(5);
// Cheap cache compare each minute; only a day change with bookings around broadcasts (Featured section rollover).
Schedule::command('spotlight:announce-day')->everyMinute()->withoutOverlapping()->onOneServer();
// Members' inbox keeps the last 15 days: every night, notifications older than that are deleted.
Schedule::command('notifications:prune --days=15')->dailyAt('03:40')->withoutOverlapping();
// A push row stuck queued/sending for over an hour will never be sent: record it as failed (stale).
Schedule::command('notifications:sweep-stale-pushes')->everyTenMinutes()->withoutOverlapping();
// Settles Razorpay orders whose webhook never arrived, expires stale unpaid orders and re-queues stuck webhook events.
Schedule::command('payments:reconcile-razorpay')->everyFiveMinutes()->withoutOverlapping(15)->onOneServer();
// Daily provider sweep for Dashboard refunds and chargebacks whose webhook was lost (applied via the webhook's own services).
Schedule::command('payments:sweep-razorpay-refunds-disputes')->dailyAt('03:10')->withoutOverlapping(30)->onOneServer();
// Read-only ledger/purchase/wallet consistency audit; a non-zero exit and a payments-log warning mean someone must look.
Schedule::command('payments:audit-consistency')->dailyAt('02:40')->withoutOverlapping()->onOneServer();
// Per-user payment anomaly alerts (monitoring only).
Schedule::command('payments:detect-anomalies')->hourly()->withoutOverlapping()->onOneServer();
// A girl whose last token expired or was pruned can no longer answer: shown offline (source session_ended).
Schedule::command('presence:sweep-ended-sessions')->everyTenMinutes()->withoutOverlapping()->onOneServer();
// The presence history on the admin user page keeps the last 90 days.
Schedule::command('presence:prune-history --days=90')->dailyAt('03:50')->withoutOverlapping();
// Hosts move down to the plan their lifetime withdrawals allow (idempotent).
Schedule::command('host-plans:enforce-eligibility')->daily()->withoutOverlapping();
// Read-only provider analytics (Agora usage, Razorpay payments, APITxT balance). Each run queues one job per provider.
Schedule::command('accounts-analytics:sync agora')->cron('15 */3 * * *')->withoutOverlapping()->onOneServer();
Schedule::command('accounts-analytics:sync razorpay')->cron('5,35 * * * *')->withoutOverlapping()->onOneServer();
// Late refunds and settlements change days that were already synced: re-read the last 35 days once a night.
Schedule::command('accounts-analytics:sync razorpay --days=35')->dailyAt('04:10')->withoutOverlapping()->onOneServer();
// A sent SMS still without a delivery report after 72 hours becomes unknown (idempotent).
Schedule::command('sms:expire-stale-delivery')->hourlyAt(40)->withoutOverlapping()->onOneServer();
Schedule::command('accounts-analytics:sync apitxt')->hourlyAt(20)->withoutOverlapping()->onOneServer();
Schedule::command('accounts-analytics:prune')->dailyAt('04:30')->withoutOverlapping()->onOneServer();
// Re-evaluates referrals whose queued evaluation was lost, then checks reward ledger entries (read-only; non-zero exit on mismatch).
Schedule::command('referrals:reconcile')->dailyAt('03:30')->withoutOverlapping(30)->onOneServer();
