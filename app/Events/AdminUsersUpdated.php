<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\DB;

/**
 * Tells open admin member pages to refresh (a member's status, presence, flags, plan, profile or listing position
 * changed, from any admin page, the website or the app). Carries only member ids and changed field NAMES, never values.
 * More than MAX_IDS ids is sent as an empty list, meaning "refresh everything".
 */
final class AdminUsersUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;
    use InteractsWithSockets;

    public const CHANNEL = 'Admin.Users';

    public const MAX_IDS = 100;

    public bool $afterCommit = true;

    /** @var list<int> */
    public readonly array $userIds;

    /** @var list<string> */
    public readonly array $fields;

    /**
     * @param  iterable<int|string>  $userIds
     * @param  iterable<string>  $fields
     */
    public function __construct(iterable $userIds = [], iterable $fields = [])
    {
        $ids = [];
        foreach ($userIds as $id) {
            $ids[(int) $id] = (int) $id;
        }
        $names = [];
        foreach ($fields as $field) {
            $names[(string) $field] = (string) $field;
        }

        $this->userIds = count($ids) > self::MAX_IDS ? [] : array_values($ids);
        $this->fields = array_values($names);
    }

    /**
     * Best effort: this is only a "refresh" hint for open admin pages, so an unreachable broadcast server (it fails
     * inside the request when the queue is `sync`) must never break the member's own action. The failure is reported.
     *
     * @param  iterable<int|string>  $userIds
     * @param  iterable<string>  $fields
     */
    public static function dispatch(iterable $userIds = [], iterable $fields = []): void
    {
        $event = new self($userIds, $fields);
        // Runs after the surrounding transaction commits (never on a rollback), and its failure is caught at that point too.
        DB::afterCommit(static fn () => rescue(static fn () => event($event), null, true));
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel(self::CHANNEL)];
    }

    public function broadcastAs(): string
    {
        return 'users.updated';
    }

    public function broadcastWith(): array
    {
        return ['user_ids' => $this->userIds, 'fields' => $this->fields];
    }
}
