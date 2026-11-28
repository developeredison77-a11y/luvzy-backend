<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HostCallPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\OutputInterface;

final class ReportLegacyHostPricing extends Command
{
    protected $signature = 'host-plans:legacy-pricing-report';

    protected $description = 'Report legacy account rates before removing user-level pricing columns.';

    public function handle(): int
    {
        foreach (['coins_per_minute_video', 'coins_per_minute_audio', 'coins_per_minute_chat'] as $column) {
            if (! Schema::hasColumn('users', $column)) {
                $this->error("Required legacy column is missing: users.{$column}");

                return self::FAILURE;
            }
        }

        $plans = HostCallPlan::query()->orderBy('id')->get();
        $rows = DB::table('users')
            ->leftJoin('user_profiles', 'user_profiles.user_id', '=', 'users.id')
            ->select([
                'users.id', 'users.is_paid_host', 'users.host_call_plan_id',
                'users.coins_per_minute_video', 'users.coins_per_minute_audio', 'users.coins_per_minute_chat',
                'user_profiles.account_type',
            ])
            ->orderBy('users.id')
            ->get();

        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['user_id', 'account_type', 'is_paid_host', 'assigned_plan_id', 'legacy_video_per_minute', 'legacy_audio_per_minute', 'legacy_chat_per_minute', 'mapping_review']);
        foreach ($rows as $row) {
            $review = 'ordinary_account_no_host_plan';
            if ((bool) $row->is_paid_host) {
                if ($row->host_call_plan_id !== null) {
                    $review = 'already_assigned';
                } else {
                    $matches = $plans->filter(fn (HostCallPlan $plan): bool => $plan->is_active
                        && (int) $plan->video_coins_per_minute === (int) $row->coins_per_minute_video
                        && (int) $plan->audio_coins_per_minute === (int) $row->coins_per_minute_audio);
                    $review = $matches->count() === 1
                        ? 'possible_'.$matches->first()->slug.'_match;_chat_rate_is_per_minute_and_requires_manual_review'
                        : 'no_unambiguous_match;_manual_assignment_required';
                }
            }

            fputcsv($stream, [
                $row->id,
                $row->account_type ?? '',
                (int) $row->is_paid_host,
                $row->host_call_plan_id ?? '',
                $row->coins_per_minute_video,
                $row->coins_per_minute_audio,
                $row->coins_per_minute_chat,
                $review,
            ]);
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        $this->output->write($csv, true, OutputInterface::OUTPUT_RAW);
        $this->newLine();
        $this->warn('Review this report securely. No plan assignments were changed. Chat rates are per minute and were not converted to package prices.');

        return self::SUCCESS;
    }
}
