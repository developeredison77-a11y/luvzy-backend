<?php

namespace Database\Seeders;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use Illuminate\Database\Seeder;

class AdminAccessSeeder extends Seeder
{
    public function run(): void
    {
        $definitions = [
            'dashboard.view' => ['View dashboard', 'dashboard'],
            'users.view' => ['View users', 'users'],
            'users.profile.view' => ['View user profile details', 'users'],
            'users.profile.moderate' => ['Review member profile photo submissions', 'users'],
            'users.contact.view' => ['View user contact details', 'users'],
            'users.update' => ['Update users', 'users'],
            'users.suspend' => ['Restrict users', 'users'],
            'stories.view' => ['View story content and analytics', 'stories'],
            'stories.approve' => ['Approve pending stories', 'stories'],
            'stories.reject' => ['Reject pending stories', 'stories'],
            'stories.remove' => ['Remove stories and comments', 'stories'],
            'stories.settings.manage' => ['Manage story settings', 'stories'],
            'stories.moderate' => ['Moderate stories', 'stories'],
            'reports.review' => ['Review reports', 'moderation'],
            'reports.evidence.view' => ['View report evidence', 'moderation'],
            'reports.child_safety.review' => ['Review and escalate child safety reports', 'moderation'],
            'conversations.view' => ['View conversation metadata', 'conversations'],
            'conversations.evidence.view' => ['Access restricted conversation evidence', 'conversations'],
            'calls.view' => ['View calls', 'calls'],
            'calls.end' => ['End calls', 'calls'],
            'payments.view' => ['View coin purchases and payment records', 'finance'],
            'payments.refund' => ['Refund coin purchases through Razorpay', 'finance'],
            'payments.reconcile' => ['Reconcile payments and replay Razorpay webhooks', 'finance'],
            'wallets.view' => ['View wallets', 'finance'],
            'wallets.adjust' => ['Adjust wallets', 'finance'],
            'coin_packages.manage' => ['Manage coin packages', 'finance'],
            'coin_revenue.manage' => ['Manage coin economy and financial assumptions', 'finance'],
            'host_plans.manage' => ['Manage host interaction plans', 'finance'],
            'spotlight.view' => ['View Featured Spotlight bookings and reporting', 'spotlight'],
            'spotlight.analytics.view' => ['View Featured Spotlight analytics', 'spotlight'],
            'spotlight.settings.manage' => ['Manage Featured Spotlight pricing and settings', 'spotlight'],
            'spotlight.calendar.manage' => ['Block and release Featured Spotlight dates', 'spotlight'],
            'spotlight.cancel' => ['Cancel Featured Spotlight bookings', 'spotlight'],
            'spotlight.refund' => ['Refund Featured Spotlight bookings', 'finance'],
            'withdrawals.review' => ['Review withdrawals', 'finance'],
            'withdrawals.approve' => ['Approve withdrawals', 'finance'],
            'withdrawals.execute' => ['Record payout execution', 'finance'],
            'settings.update' => ['Update settings', 'settings'],
            'gifts.view' => ['View gift transactions', 'finance'],
            'gifts.settings.manage' => ['Manage gift catalog and gift limits', 'finance'],
            'support.manage' => ['Manage contact requests', 'support'],
            'notifications.templates.manage' => ['Manage notification templates and campaigns', 'notifications'],
            'notifications.automatic.manage' => ['Manage automatic notifications', 'notifications'],
            'admins.manage' => ['Manage administrators and roles', 'administration'],
            'admins.mfa.reset' => ["Reset another administrator's two-factor authentication", 'administration'],
            'audit_logs.view' => ['View audit logs', 'audit'],
            'accounts_analytics.view' => ['View accounts analytics', 'accounts_analytics'],
            'accounts_analytics.sync' => ['Sync provider analytics and acknowledge alerts', 'accounts_analytics'],
            'accounts_analytics.manage' => ['Manage accounts analytics settings', 'accounts_analytics'],
            'referrals.view' => ['View referrals and referral rewards', 'referrals'],
            'referrals.manage' => ['Review, approve and void referral rewards and manage referral codes', 'referrals'],
            'referrals.settings.manage' => ['Manage referral programme settings', 'referrals'],
            'app_settings.view' => ['View app version, migration, maintenance and website banner settings', 'app_settings'],
            'app_settings.manage' => ['Manage app version, migration, maintenance and website banner settings', 'app_settings'],
            'exports.create' => ['Export authorized data', 'exports'],
        ];

        $permissions = collect($definitions)->mapWithKeys(static function (array $definition, string $slug): array {
            return [$slug => AdminPermission::query()->updateOrCreate(
                ['slug' => $slug],
                ['name' => $definition[0], 'module' => $definition[1]],
            )];
        });

        $roles = [
            'super-admin' => ['Super Admin', array_keys($definitions)],
            'operations-admin' => ['Operations Admin', ['dashboard.view', 'users.view', 'users.profile.view', 'users.update', 'users.suspend', 'reports.review', 'conversations.view', 'calls.view', 'calls.end', 'spotlight.view', 'spotlight.calendar.manage', 'spotlight.cancel']],
            'finance-manager' => ['Finance Manager', ['dashboard.view', 'payments.view', 'payments.refund', 'payments.reconcile', 'calls.view', 'wallets.view', 'wallets.adjust', 'coin_packages.manage', 'host_plans.manage', 'coin_revenue.manage', 'withdrawals.review', 'withdrawals.approve', 'withdrawals.execute', 'gifts.view', 'gifts.settings.manage', 'audit_logs.view', 'spotlight.view', 'spotlight.analytics.view', 'spotlight.settings.manage', 'spotlight.calendar.manage', 'spotlight.cancel', 'spotlight.refund', 'accounts_analytics.view', 'accounts_analytics.sync', 'accounts_analytics.manage', 'referrals.view', 'referrals.manage', 'referrals.settings.manage']],
            'customer-support' => ['Customer Support', ['dashboard.view', 'users.view', 'users.contact.view', 'conversations.view', 'support.manage']],
            'content-moderator' => ['Content Moderator', ['dashboard.view', 'users.view', 'users.suspend', 'users.profile.moderate', 'stories.view', 'stories.approve', 'stories.reject', 'stories.remove', 'stories.moderate', 'reports.review', 'audit_logs.view', 'conversations.view']],
            'analytics-viewer' => ['Analytics Viewer', ['dashboard.view']],
        ];

        foreach ($roles as $slug => [$name, $permissionSlugs]) {
            $role = AdminRole::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'description' => 'Initial configurable role template', 'is_system' => true],
            );

            $role->permissions()->syncWithoutDetaching($permissions->only($permissionSlugs)->pluck('id')->all());
        }
    }
}
