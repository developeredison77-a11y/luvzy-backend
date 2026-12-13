<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PruneOldNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_keeps_the_last_15_days_and_deletes_older_rows_read_or_unread(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $this->row($member, 'Old unread', now()->subDays(40));
        $this->row($member, 'Old read', now()->subDays(16), read: true);
        $this->row($other, 'Just over', now()->subDays(15)->subMinute());
        $this->row($member, 'Recent', now()->subDays(14));
        $this->row($other, 'Today', now());

        $this->artisan('notifications:prune')->expectsOutputToContain('Removed 3 notifications older than 15 days')->assertSuccessful();

        $this->assertSame(['Recent', 'Today'], DB::table('user_notifications')->orderBy('id')->pluck('title')->all());
        $this->artisan('notifications:prune')->expectsOutputToContain('Removed 0 notifications')->assertSuccessful();
    }

    public function test_it_keeps_delivery_statistics_for_90_days(): void
    {
        $member = User::factory()->create();
        $row = fn (\DateTimeInterface $at): int => DB::table('notification_deliveries')->insertGetId([
            'user_id' => $member->id, 'source' => 'automatic', 'in_app_status' => 'stored', 'push_status' => 'accepted', 'created_at' => $at, 'updated_at' => $at,
        ]);
        $old = $row(now()->subDays(91));
        $recent = $row(now()->subDays(60));

        $this->artisan('notifications:prune')->expectsOutputToContain('1 delivery rows older than 90 days')->assertSuccessful();

        $this->assertSame([$recent], DB::table('notification_deliveries')->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $this->assertNotContains($old, DB::table('notification_deliveries')->pluck('id')->all());
        $this->artisan('notifications:prune', ['--delivery-days' => 0])->assertFailed();
    }

    public function test_it_deletes_a_backlog_larger_than_one_batch(): void
    {
        $member = User::factory()->create();
        $old = now()->subDays(20);
        foreach (array_chunk(range(1, 2500), 500) as $chunk) {
            DB::table('user_notifications')->insert(array_map(fn (int $i): array => ['user_id' => $member->id, 'campaign_run_id' => null, 'title' => 'Old '.$i, 'message' => 'x', 'type' => 'system', 'created_at' => $old, 'updated_at' => $old], $chunk));
        }
        $this->row($member, 'Recent', now()->subDay());

        $this->artisan('notifications:prune')->assertSuccessful();

        $this->assertSame(['Recent'], DB::table('user_notifications')->pluck('title')->all());
    }

    public function test_it_runs_every_night_keeping_15_days_and_refuses_a_bad_retention(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'notifications:prune --days=15'));
        $this->assertNotNull($event);
        $this->assertSame('40 3 * * *', $event->expression);
        $this->artisan('notifications:prune', ['--days' => 0])->assertFailed();
    }

    private function row(User $user, string $title, \DateTimeInterface $at, bool $read = false): void
    {
        DB::table('user_notifications')->insert(['user_id' => $user->id, 'campaign_run_id' => null, 'title' => $title, 'message' => 'x', 'type' => 'system', 'read_at' => $read ? $at : null, 'created_at' => $at, 'updated_at' => $at]);
    }
}
