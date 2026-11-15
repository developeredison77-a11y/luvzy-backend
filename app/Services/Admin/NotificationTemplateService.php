<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\NotificationTemplate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class NotificationTemplateService
{
    public function create(Request $request, AdminUser $actor, array $data): NotificationTemplate
    {
        return DB::transaction(function () use ($request, $actor, $data): NotificationTemplate {
            $template = NotificationTemplate::query()->create([
                'channel' => 'in_app',
                'title' => $data['title'],
                'message' => $data['message'],
                'created_by_admin_id' => $actor->id,
                'updated_by_admin_id' => $actor->id,
            ]);

            app(AdminAuditService::class)->record(
                $request,
                'notification_templates.created',
                'succeeded',
                $actor,
                NotificationTemplate::class,
                $template->id,
                $data['reason'],
                null,
                $this->auditValues($template),
            );

            return $template;
        });
    }

    public function update(Request $request, AdminUser $actor, NotificationTemplate $template, array $data): NotificationTemplate
    {
        return DB::transaction(function () use ($request, $actor, $template, $data): NotificationTemplate {
            $locked = NotificationTemplate::query()->lockForUpdate()->findOrFail($template->id);
            $before = $this->auditValues($locked);
            $locked->fill([
                'title' => $data['title'],
                'message' => $data['message'],
                'updated_by_admin_id' => $actor->id,
            ])->save();

            app(AdminAuditService::class)->record(
                $request,
                'notification_templates.updated',
                'succeeded',
                $actor,
                NotificationTemplate::class,
                $locked->id,
                $data['reason'],
                $before,
                $this->auditValues($locked),
            );

            return $locked;
        });
    }

    private function auditValues(Model $template): array
    {
        return [
            'channel' => $template->getAttribute('channel'),
            'title' => $template->getAttribute('title'),
            'content_length' => mb_strlen((string) $template->getAttribute('message')),
            'content_fingerprint' => hash('sha256', $template->getAttribute('title')."\0".$template->getAttribute('message')),
        ];
    }
}
