<?php

use App\Events\AdminContactRequestsUpdated;
use App\Http\Middleware\EnsureAdminSessionIsCurrent;
use App\Models\AdminUser;
use App\Models\User;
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
    // channel (it tells her when she is verified or accepted).
    return $user instanceof User
        && in_array($role, ['boy', 'girl'], true)
        && $user->profile()->where('account_type', $role)->exists()
        && ! $user->isAwaitingVerification()
        && ! app(HostTermsService::class)->requiresAcceptance($user);
});

// Admin panel: only active admins who manage contact requests (admin session guard, see routes/web.php).
// A password-only session is not enough: it must have passed MFA (when enforced) and still match the admin's password.
Broadcast::channel(AdminContactRequestsUpdated::CHANNEL, function ($admin) {
    if (! $admin instanceof AdminUser || ! $admin->hasPermission('support.manage')) {
        return false;
    }
    $request = request();
    if (! EnsureAdminSessionIsCurrent::sessionIsCurrent($request, $admin)) {
        return false;
    }

    return ! AdminMfaService::enforced() || app(AdminMfaService::class)->sessionVerified($request, $admin);
}, ['guards' => ['admin']]);
