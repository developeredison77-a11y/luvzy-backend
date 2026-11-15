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
            'users.contact.view' => ['View user contact details', 'users'],
            'users.update' => ['Update users', 'users'],
            'users.suspend' => ['Restrict users', 'users'],
            'cities.manage' => ['Manage registration cities', 'users'],
            'stories.moderate' => ['Moderate stories', 'stories'],
            'reports.review' => ['Review reports', 'moderation'],
            'reports.evidence.view' => ['View report evidence', 'moderation'],
            'conversations.view' => ['View conversation metadata', 'conversations'],
            'conversations.evidence.view' => ['Access restricted conversation evidence', 'conversations'],
            'calls.view' => ['View calls', 'calls'],
            'wallets.view' => ['View wallets', 'finance'],
            'wallets.adjust' => ['Adjust wallets', 'finance'],
            'coin_packages.manage' => ['Manage coin packages', 'finance'],
            'withdrawals.review' => ['Review withdrawals', 'finance'],
            'withdrawals.approve' => ['Approve withdrawals', 'finance'],
            'withdrawals.execute' => ['Record payout execution', 'finance'],
            'settings.update' => ['Update settings', 'settings'],
            'notifications.templates.manage' => ['Manage in-app notification drafts', 'notifications'],
            'admins.manage' => ['Manage administrators and roles', 'administration'],
            'audit_logs.view' => ['View audit logs', 'audit'],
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
            'operations-admin' => ['Operations Admin', ['dashboard.view', 'users.view', 'users.profile.view', 'users.update', 'users.suspend', 'reports.review', 'conversations.view', 'calls.view']],
            'finance-manager' => ['Finance Manager', ['dashboard.view', 'wallets.view', 'wallets.adjust', 'coin_packages.manage', 'withdrawals.review', 'withdrawals.approve', 'withdrawals.execute', 'audit_logs.view']],
            'customer-support' => ['Customer Support', ['dashboard.view', 'users.view', 'users.contact.view', 'conversations.view']],
            'content-moderator' => ['Content Moderator', ['dashboard.view', 'users.view', 'users.suspend', 'stories.moderate', 'reports.review', 'audit_logs.view', 'conversations.view']],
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
