<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Events\MemberPageUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AppSettings\AppSettingsSectionRequest;
use App\Http\Requests\Admin\AppSettings\UpdateAppMaintenanceRequest;
use App\Http\Requests\Admin\AppSettings\UpdateAppMigrationRequest;
use App\Http\Requests\Admin\AppSettings\UpdateAppVersionRequest;
use App\Http\Requests\Admin\AppSettings\UpdateWebsiteBannerRequest;
use App\Models\AppSetting;
use App\Services\Admin\AdminAuditService;
use App\Services\AppSettings\AppSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

final class AppSettingsController extends Controller
{
    /** Columns each section owns; the audit log records exactly these before and after a save. */
    private const SECTIONS = [
        'version' => ['label' => 'App version', 'columns' => ['android_latest_version', 'android_min_version', 'android_update_url', 'android_update_message', 'android_update_mode', 'android_update_enabled']],
        'migration' => ['label' => 'App migration', 'columns' => ['migration_enabled', 'migration_app_name', 'migration_package_id', 'migration_store_url', 'migration_title', 'migration_description']],
        'maintenance' => ['label' => 'Maintenance', 'columns' => ['android_maintenance_enabled', 'website_maintenance_enabled', 'maintenance_title', 'maintenance_description', 'maintenance_restore_message']],
        'banner' => ['label' => 'Website Play Store banner', 'columns' => ['website_banner_enabled', 'website_banner_text', 'website_banner_url', 'website_banner_button_text']],
    ];

    public function show(Request $request, AppSettingsService $settings): Response
    {
        $row = AppSetting::current();
        $suggestion = $settings->installedVersionSuggestion();
        $columns = array_merge(...array_column(self::SECTIONS, 'columns'));

        return Inertia::render('Admin/AppSettings/Index', [
            'settings' => $row->only($columns),
            'suggestedLatestVersion' => $suggestion['version'] ?? null,
            'suggestedLatestVersionMembers' => $suggestion['members'] ?? 0,
            'updatedAt' => $row->updated_at?->toIso8601String(),
            'can' => ['manage' => (bool) $request->user('admin')?->hasPermission('app_settings.manage')],
        ]);
    }

    public function updateVersion(UpdateAppVersionRequest $request, AdminAuditService $audit, AppSettingsService $settings): RedirectResponse
    {
        return $this->save('version', $request, $audit, $settings);
    }

    public function updateMigration(UpdateAppMigrationRequest $request, AdminAuditService $audit, AppSettingsService $settings): RedirectResponse
    {
        return $this->save('migration', $request, $audit, $settings);
    }

    public function updateMaintenance(UpdateAppMaintenanceRequest $request, AdminAuditService $audit, AppSettingsService $settings): RedirectResponse
    {
        return $this->save('maintenance', $request, $audit, $settings);
    }

    public function updateBanner(UpdateWebsiteBannerRequest $request, AdminAuditService $audit, AppSettingsService $settings): RedirectResponse
    {
        return $this->save('banner', $request, $audit, $settings);
    }

    private function save(string $section, AppSettingsSectionRequest $request, AdminAuditService $audit, AppSettingsService $settings): RedirectResponse
    {
        $admin = $request->user('admin');
        $columns = self::SECTIONS[$section]['columns'];
        $after = $request->settings();
        AppSetting::current();
        DB::transaction(function () use ($section, $request, $audit, $settings, $admin, $columns, $after): void {
            $row = AppSetting::query()->lockForUpdate()->findOrFail(AppSetting::ROW_ID);
            $before = $row->only($columns);
            $row->fill($after)->forceFill(['updated_by_admin_id' => $admin->getKey()])->save();
            $audit->record($request, "app_settings.{$section}_updated", 'succeeded', $admin, AppSetting::class, AppSetting::ROW_ID, $request->reason(), $before, $row->only($columns));
            // Cleared only once the save is committed, so a request in between cannot re-cache the old values.
            DB::afterCommit(fn () => $settings->forget());
        });
        $this->broadcast();

        return back()->with('success', self::SECTIONS[$section]['label'].' settings saved.');
    }

    /** Open apps and the website re-read /app-status right away. Sent in the request itself: a queued event could lag behind the saved change. */
    private function broadcast(): void
    {
        foreach (['boy', 'girl'] as $audience) {
            try {
                event(new MemberPageUpdated(0, ['app_status'], $audience, true));
            } catch (Throwable $exception) {
                // A realtime transport failure must never undo or fail a saved setting.
                report($exception);
            }
        }
    }
}
