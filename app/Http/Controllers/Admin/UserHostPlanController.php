<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Events\MemberPageUpdated;
use App\Http\Controllers\Admin\Concerns\RefusesDeletedMembers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResetUserHostPlanWaitRequest;
use App\Http\Requests\Admin\UpdateUserHostPlanRequest;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\AdminMemberPageUpdates;
use App\Services\HostCallPlanSelectionService;
use App\Services\Notifications\MemberNotificationService;
use Illuminate\Http\RedirectResponse;
use Throwable;

/** Admin actions on a host's plan: move her to another plan, or lift her plan-change wait. Needs `users.update`. */
final class UserHostPlanController extends Controller
{
    use RefusesDeletedMembers;

    /** What changes for others when her plan changes (her prices show on profiles, chats and calls). */
    private const PLAN_RESOURCES = ['profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'earnings', 'home', 'account'];

    public function __construct(
        private readonly HostCallPlanSelectionService $plans,
        private readonly AdminAuditService $audit,
        private readonly MemberNotificationService $notifications,
    ) {}

    public function update(UpdateUserHostPlanRequest $request, User $user): RedirectResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');
        $this->refuseDeleted($user);
        [$host, $previous] = $this->plans->assignByAdmin($user, (int) $request->validated('plan_id'));
        $planName = (string) $host->hostCallPlan?->name;
        $this->audit->record($request, 'users.host_plan_changed', 'succeeded', $admin, User::class, $host->getKey(), (string) $request->validated('reason'),
            ['host_call_plan_id' => $previous], ['host_call_plan_id' => $host->host_call_plan_id]);
        $this->notifications->notifyKey($host, 'notifications.host_plan_changed.title', 'notifications.host_plan_changed.message', ['plan' => $planName], 'host_plan.changed', ['path' => '/host-plans']);
        $this->announce((int) $host->getKey(), true);

        return back()->with('success', 'Her plan is now '.$planName.'.');
    }

    public function resetWait(ResetUserHostPlanWaitRequest $request, User $user): RedirectResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');
        $this->refuseDeleted($user);
        $host = $this->plans->resetWait($user);
        $this->audit->record($request, 'users.host_plan_wait_reset', 'succeeded', $admin, User::class, $host->getKey(), (string) $request->validated('reason'),
            null, ['host_plan_wait_reset_at' => $host->host_plan_wait_reset_at?->toISOString()]);
        $this->notifications->notifyKey($host, 'notifications.host_plan_wait_reset.title', 'notifications.host_plan_wait_reset.message', [], 'host_plan.wait_reset', ['path' => '/host-plans']);
        $this->announce((int) $host->getKey());

        return back()->with('success', 'Plan-change wait reset. She can switch plans now.');
    }

    private function announce(int $hostId, bool $pricesChanged = false): void
    {
        try {
            event(new MemberPageUpdated($hostId, self::PLAN_RESOURCES));
            if ($pricesChanged) {
                // Boys see her prices, so their pages refresh too.
                app(AdminMemberPageUpdates::class)->broadcastForAccountTypes('girl', 'girl');
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
