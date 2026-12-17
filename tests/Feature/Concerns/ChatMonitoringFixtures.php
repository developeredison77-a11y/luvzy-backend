<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

/** Raw-insert fixtures for the admin Chat Monitoring tests: timestamps stay exactly as given, nothing touches the chat services. */
trait ChatMonitoringFixtures
{
    protected function makeAdmin(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Chat Admin',
            'email' => $roleSlug.'-'.Str::lower(Str::random(8)).'@chatmon.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
            'is_active' => true,
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));

        return $admin;
    }

    protected function adminWithRole(string $roleSlug): AdminUser
    {
        $admin = $this->makeAdmin($roleSlug);
        $this->actingAsAdmin($admin);

        return $admin;
    }

    /** @param  list<string>  $permissions */
    protected function adminWithPermissions(array $permissions): AdminUser
    {
        $slug = 'custom-'.Str::lower(Str::random(8));
        $role = AdminRole::query()->create(['name' => 'Custom '.$slug, 'slug' => $slug]);
        $role->permissions()->attach(AdminPermission::query()->whereIn('slug', $permissions)->pluck('id'));

        return $this->adminWithRole($slug);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function member(string $name, array $attributes = []): User
    {
        return User::factory()->create(['name' => $name] + $attributes);
    }

    protected function conversation(int $boy, int $girl, ?string $updatedAt = null, ?int $id = null, ?string $createdAt = null): int
    {
        $at = $updatedAt ?? now()->toDateTimeString();
        $row = ['boy_user_id' => $boy, 'girl_user_id' => $girl, 'created_at' => $createdAt ?? $at, 'updated_at' => $at];
        if ($id !== null) {
            $row['id'] = $id;
        }

        return (int) DB::table('chat_conversations')->insertGetId($row);
    }

    /** A fresh boy and girl plus their conversation. @return array{0: int, 1: int, 2: int} [conversation, boy, girl] */
    protected function freshConversation(?string $updatedAt = null, ?int $id = null, string $boyName = 'Boy Member', string $girlName = 'Girl Member'): array
    {
        $boy = $this->member($boyName);
        $girl = $this->member($girlName);

        return [$this->conversation($boy->id, $girl->id, $updatedAt, $id), $boy->id, $girl->id];
    }

    protected function message(int $conversation, int $sender, int $recipient, string $body, ?string $at = null, ?string $readAt = null, ?string $deliveredAt = null): int
    {
        $at ??= now()->toDateTimeString();

        return (int) DB::table('chat_messages')->insertGetId([
            'conversation_id' => $conversation,
            'sender_id' => $sender,
            'recipient_id' => $recipient,
            'body' => $body,
            'idempotency_key' => (string) Str::uuid(),
            'read_at' => $readAt,
            'delivered_at' => $deliveredAt,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    protected function report(?int $reporter, ?int $reported, string $status = 'open', string $category = 'harassment'): int
    {
        return (int) DB::table('user_reports')->insertGetId([
            'reporter_user_id' => $reporter,
            'reported_user_id' => $reported,
            'category' => $category,
            'status' => $status,
            'priority' => 'normal',
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ]);
    }

    protected function reportedMessage(int $reportId, int $conversation, ?int $messageId, int $sender, string $snapshot): int
    {
        return (int) DB::table('user_report_messages')->insertGetId([
            'user_report_id' => $reportId,
            'chat_message_id' => $messageId,
            'conversation_id' => $conversation,
            'sender_id' => $sender,
            'body_snapshot' => $snapshot,
            'sent_at' => now()->toDateTimeString(),
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ]);
    }

    protected function interaction(int $user, int $target, string $type): void
    {
        DB::table('user_interactions')->insert(['user_id' => $user, 'target_user_id' => $target, 'type' => $type, 'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()]);
    }

    /** Inertia props of a page response as a plain array. @return array<string, mixed> */
    protected function props(TestResponse $response): array
    {
        $props = [];
        $response->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}
