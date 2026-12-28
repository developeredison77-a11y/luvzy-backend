<?php

use App\Events\AdminChildSafetyReportReceived;
use App\Events\AdminContactRequestsUpdated;
use App\Events\AdminUsersUpdated;
use App\Http\Middleware\EnsureAdminSessionIsCurrent;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserReport;
use App\Services\Admin\AdminMfaService;
use App\Services\Legal\HostTermsService;
use Illuminate\Support\Facades\Broadcast;

// Member channels accept members only: the admin panel's auth endpoint resolves an AdminUser, whose id must never
// match a member's channel.
Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return $user instanceof User && (int) $user->id === (int) $id;
});

Broadcast::channel('App.Members.{role}', function ($user, $role) {
    // A girl still waiting for verification, or who has not accepted the current Host Terms, gets only her own
    // channel (it tells her when she is verified or accepted). So does a locked member (deactivated, or her
    // verification removed by an admin): broadcasting auth admits a lock session, but never this audience channel.
    // Nor does a member who fails the age rule.
    return $user instanceof User
        && in_array($role, ['boy', 'girl'], true)
        && $user->profile()->where('account_type', $role)->exists()
        && $user->status === 'active'
        && $user->meetsAgeRule()
        && ! $user->verificationRemovedByAdmin()
        && ! $user->isAwaitingVerification()
        && ! app(HostTermsService::class)->requiresAcceptance($user);
});

// Admin panel channels: only active admins holding the channel's permission (admin session guard, see routes/web.php).
// A password-only session is not enough: it must have passed MFA (when enforced) and still match the admin's password.
// Member Sanctum tokens never reach these: only the admin guard is listed, and the user must be an AdminUser.
$authorizeAdminChannel = static function ($admin, string $permission): bool {
    if (! $admin instanceof AdminUser || ! $admin->hasPermission($permission)) {
        return false;
    }
    $request = request();
    if (! EnsureAdminSessionIsCurrent::sessionIsCurrent($request, $admin)) {
        return false;
    }

    return ! AdminMfaService::enforced() || app(AdminMfaService::class)->sessionVerified($request, $admin);
};

Broadcast::channel(AdminContactRequestsUpdated::CHANNEL, fn ($admin) => $authorizeAdminChannel($admin, 'support.manage'), ['guards' => ['admin']]);

// Member status, presence, flags, plan and profile changes for the admin member pages.
Broadcast::channel(AdminUsersUpdated::CHANNEL, fn ($admin) => $authorizeAdminChannel($admin, 'users.view'), ['guards' => ['admin']]);

// Urgent report alerts (ids and category only), for child safety reviewers.
Broadcast::channel(AdminChildSafetyReportReceived::CHANNEL, fn ($admin) => $authorizeAdminChannel($admin, UserReport::CHILD_SAFETY_PERMISSION), ['guards' => ['admin']]);
