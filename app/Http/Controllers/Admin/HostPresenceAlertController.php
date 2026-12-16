<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\Admin\AdminAuditService;
use App\Services\Notifications\HostPresenceAlerts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The two Hosts-list buttons: "Notify boys" (a host is online) and "Remind host (offline)". Each only queues work:
 * no request here ever calls FCM or loops over boys. The per-host limits live in HostPresenceAlerts.
 */
final class HostPresenceAlertController extends Controller
{
    public function notifyOnline(Request $request, User $user, HostPresenceAlerts $alerts, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof AdminUser, 403);

        $result = $alerts->queueOnlineBroadcast((int) $user->getKey());
        if ($result !== HostPresenceAlerts::SENT) {
            return back()->with('error', match ($result) {
                HostPresenceAlerts::NOT_A_HOST => 'Only host accounts can be announced to boys.',
                HostPresenceAlerts::NOT_ONLINE => 'This host must be online, active and verified before boys can be notified.',
                HostPresenceAlerts::DENIED => 'The "host is online" notification is switched off under Automatic notifications.',
                HostPresenceAlerts::THROTTLED => 'Boys were already notified about this host recently. Try again in '.$this->minutes($alerts->onlineWaitSeconds((int) $user->getKey())).'.',
                default => 'The notification could not be queued. Try again.',
            });
        }

        $audit->record($request, 'users.online_broadcast_queued', 'succeeded', $admin, User::class, $user->getKey(), null, null, ['notification' => 'host_online_broadcast']);

        return back()->with('success', 'Notifying all eligible boys that '.($user->name ?: 'this host').' is online. Delivery runs in the background.');
    }

    public function notifyOffline(Request $request, User $user, HostPresenceAlerts $alerts, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof AdminUser, 403);

        $result = $alerts->sendOfflineAlert((int) $user->getKey());
        if ($result !== HostPresenceAlerts::SENT) {
            return back()->with('error', match ($result) {
                HostPresenceAlerts::NOT_A_HOST => 'Only active host accounts can get this reminder.',
                HostPresenceAlerts::NOT_OFFLINE => 'This host is online, so there is nothing to remind her about.',
                HostPresenceAlerts::ALERTS_OFF => 'This host turned off offline alerts in her notification settings.',
                HostPresenceAlerts::DENIED => 'The "host offline" notification is switched off under Automatic notifications, or the host turned notifications off.',
                HostPresenceAlerts::THROTTLED => 'This host was reminded recently. Try again in '.$this->minutes($alerts->offlineWaitSeconds((int) $user->getKey())).'.',
                default => 'The reminder could not be queued. Try again.',
            });
        }

        $audit->record($request, 'users.offline_alert_sent', 'succeeded', $admin, User::class, $user->getKey(), null, null, ['notification' => 'host_offline_alert']);

        return back()->with('success', 'Offline reminder sent to '.($user->name ?: 'the host').'.');
    }

    private function minutes(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return $minutes === 1 ? '1 minute' : $minutes.' minutes';
    }
}
