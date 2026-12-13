<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Events\AdminUsersUpdated;
use App\Exceptions\Admin\StaleMemberEditException;
use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A member's listing position (`users.order_number`): the website listings (Explore, Home, Online) show lower numbers
 * first. Each position belongs to one member.
 */
final class UserDisplayOrderService
{
    public const MAX_POSITION = 99_999_999;

    /** The next position nobody uses (one after the highest). */
    public function nextFreePosition(): int
    {
        return (int) DB::table('users')->max('order_number') + 1;
    }

    /** The member already holding `$position`, other than `$except`. */
    public function holderOf(int $position, ?int $except = null): ?User
    {
        return User::query()
            ->where('order_number', $position)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->first(['id', 'name']);
    }

    public static function takenMessage(int $position, User $holder): string
    {
        return 'Listing position '.$position.' is already used by '.($holder->name ?: 'another member').' (#'.$holder->getKey().'). Choose a different position.';
    }

    /**
     * Gives the member listing position `$position`, unless another member has it (checked again under lock, so two
     * admins cannot take the same position at once). Audited; both audiences' listings refresh. Returns the old and new
     * positions, or null when nothing changed.
     *
     * @return array{from: int, to: int}|null
     *
     * @throws ValidationException when the position belongs to another member
     * @throws StaleMemberEditException when `$expectedPosition` is given and the member's position is no longer that
     */
    public function setPosition(Request $request, AdminUser $actor, User $user, int $position, string $reason, ?int $expectedPosition = null): ?array
    {
        $changed = DB::transaction(function () use ($request, $actor, $user, $position, $reason, $expectedPosition): ?array {
            $rows = User::query()
                ->where(fn ($query) => $query->whereKey($user->getKey())->orWhere('order_number', $position))
                ->lockForUpdate()
                ->get(['id', 'name', 'order_number']);
            $member = $rows->firstWhere('id', $user->getKey());
            if ($member === null) {
                return null;
            }
            // The position the admin saw when the form loaded, compared under the lock: someone else moved this member since.
            if ($expectedPosition !== null && (int) $member->order_number !== $expectedPosition) {
                throw new StaleMemberEditException(['display_position']);
            }
            $holder = $rows->first(fn (User $row): bool => (int) $row->getKey() !== (int) $user->getKey() && (int) $row->order_number === $position);
            if ($holder !== null) {
                throw ValidationException::withMessages(['display_position' => self::takenMessage($position, $holder)]);
            }
            $from = (int) $member->order_number;
            if ($from === $position) {
                return null;
            }

            DB::table('users')->where('id', $user->getKey())->update(['order_number' => $position]);
            AdminUsersUpdated::dispatch([$user->getKey()], ['order_number']); // the query builder bypasses the User observer
            app(AdminAuditService::class)->record(
                $request,
                'users.reordered',
                'succeeded',
                $actor,
                User::class,
                $user->getKey(),
                $reason,
                ['position' => $from],
                ['position' => $position, 'source' => 'edit_form'],
            );

            return ['from' => $from, 'to' => $position];
        });

        if ($changed !== null) {
            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes('boy', 'girl');
        }

        return $changed;
    }
}
