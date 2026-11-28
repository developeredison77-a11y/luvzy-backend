<?php

use App\Events\AdminContactRequestsUpdated;
use App\Models\AdminUser;
use App\Models\User;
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
Broadcast::channel(AdminContactRequestsUpdated::CHANNEL, function ($admin) {
    return $admin instanceof AdminUser && $admin->hasPermission('support.manage');
}, ['guards' => ['admin']]);
