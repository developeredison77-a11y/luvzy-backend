<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner decision (2026-11-21): every girl is a host who earns her plan share. Existing girls become paid hosts,
 * girls without a plan get the default plan, and a plan that was only assigned automatically (one selection row,
 * never chosen by her) no longer counts as a choice, so she can pick another plan straight away.
 * The admin "Paid host" switch still turns earning off for one member.
 */
return new class extends Migration
{
    public function up(): void
    {
        $girls = DB::table('user_profiles')->where('account_type', 'girl')->select('user_id');

        $default = DB::table('host_call_plans')->where('is_active', true)->whereNull('deleted_at')->orderByDesc('is_default')->orderBy('sort_order')->orderBy('id')->first();
        if ($default !== null) {
            $now = now();
            DB::table('users')->whereIn('id', $girls)->whereNull('host_call_plan_id')
                ->chunkById(500, function ($users) use ($default, $now): void {
                    foreach ($users as $user) {
                        DB::table('users')->where('id', $user->id)->update(['host_call_plan_id' => $default->id]);
                        DB::table('host_call_plan_selections')->insert([
                            'host_user_id' => $user->id, 'host_call_plan_id' => $default->id, 'plan_name' => $default->name, 'plan_slug' => $default->slug,
                            'chat_message_limit' => $default->chat_message_limit, 'chat_coins_per_package' => $default->chat_coins_per_package,
                            'audio_coins_per_minute' => $default->audio_coins_per_minute, 'video_coins_per_minute' => $default->video_coins_per_minute,
                            'commission_percentage' => $default->commission_percentage, 'selected_at' => $now,
                        ]);
                    }
                });
        }

        // Girls with a plan earn on it (none exists yet: they stay regular members until a plan is created), except
        // girls an administrator deliberately switched off as paid hosts: that decision stands.
        $switchedOff = $this->switchedOffByAdmin();
        DB::table('users')->whereIn('id', $girls)->whereNotNull('host_call_plan_id')
            ->when($switchedOff !== [], fn ($query) => $query->whereNotIn('id', $switchedOff))
            ->update(['is_paid_host' => true]);

        // A plan given automatically at sign-up (her only history row, set when the account was created) is not her
        // choice: she may pick another at once. Plans she or an admin chose later keep their 7-day wait.
        $onlyOneRow = DB::table('host_call_plan_selections')->select('host_user_id')->groupBy('host_user_id')->havingRaw('COUNT(*) = 1');
        DB::table('users')->whereIn('id', $girls)->whereIn('id', $onlyOneRow)->whereNotNull('host_plan_selected_at')
            ->select(['id', 'created_at', 'host_plan_selected_at'])->orderBy('id')
            ->each(function ($user): void {
                $created = strtotime((string) $user->created_at);
                $selected = strtotime((string) $user->host_plan_selected_at);
                if ($created !== false && $selected !== false && abs($selected - $created) <= 600) {
                    DB::table('users')->where('id', $user->id)->update(['host_plan_selected_at' => null]);
                }
            });
    }

    /** @return list<int> members whose latest admin edit turned "Paid host" off */
    private function switchedOffByAdmin(): array
    {
        $latest = [];
        DB::table('admin_audit_logs')->where('action', 'users.updated')->orderBy('id')->select(['id', 'subject_id', 'before_values', 'after_values'])
            ->each(function ($row) use (&$latest): void {
                $after = json_decode((string) $row->after_values, true);
                if (is_array($after) && array_key_exists('is_paid_host', $after)) {
                    $before = json_decode((string) $row->before_values, true);
                    $latest[(int) $row->subject_id] = ['before' => (bool) ($before['is_paid_host'] ?? false), 'after' => (bool) $after['is_paid_host']];
                }
            });

        return array_keys(array_filter($latest, fn (array $change): bool => $change['before'] && ! $change['after']));
    }

    public function down(): void
    {
        // Data change only: earlier paid-host flags and selection dates are not recorded, so nothing is reverted.
    }
};
