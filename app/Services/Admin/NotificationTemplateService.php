<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\NotificationTemplate;
use App\Rules\NotificationImagePath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class NotificationTemplateService
{
    public const CATEGORIES = ['requested', 'engagement', 'calling', 'coins', 'host', 'retention', 'system', 'custom'];

    /** `{name}` is the member's first name: the only value a campaign fills in. */
    public const CAMPAIGN_PLACEHOLDERS = ['name'];

    /** Screens a deep link may open (the dynamic `/chats/{id}` and `/profile/{id}` need an id and are set per campaign). */
    public const DEEP_LINKS = ['/home', '/calls', '/wallet', '/earnings', '/notifications', '/settings', '/host-plans', '/spotlight', '/referrals', '/chats'];

    public const IMAGE_MAX_KB = 1024;

    public const IMAGE_MAX_PIXELS = 2048;

    private const CONTENT_FIELDS = ['title', 'message', 'title_boys', 'message_boys', 'title_girls', 'message_girls', 'deep_link', 'image_path'];

    /** @return list<string> the `{token}` names used in a text */
    public static function placeholdersIn(string $text): array
    {
        preg_match_all('/\{(\w+)\}/', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Stores an uploaded notification image on the public disk and returns its path. The request validated type and size.
     * The file is decoded and written again with GD (jpg, png or webp, as detected from the bytes, not the client's claim):
     * metadata (EXIF, GPS) and anything appended to the file (a polyglot) are dropped, and a file GD cannot decode is refused.
     */
    public function storeImage(UploadedFile $file): string
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($bytes);
        $image = $info === false ? false : @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages(['image' => 'The image could not be read. Upload a valid jpg, png or webp file.']);
        }

        ob_start();
        try {
            switch ($info['mime']) {
                case 'image/png':
                    $extension = 'png';
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                    imagepng($image, null, 6);
                    break;
                case 'image/webp':
                    $extension = 'webp';
                    imagepalettetotruecolor($image);
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                    imagewebp($image, null, 85);
                    break;
                default:
                    $extension = 'jpg';
                    imagejpeg($image, null, 88);
            }
        } finally {
            $clean = (string) ob_get_clean();
            imagedestroy($image);
        }
        if ($clean === '') {
            throw ValidationException::withMessages(['image' => 'The image could not be processed.']);
        }

        $path = NotificationImagePath::DIRECTORY.'/'.Str::uuid()->toString().'.'.$extension;
        Storage::disk('public')->put($path, $clean);

        return $path;
    }

    /** Creates a campaign template. Automatic templates are seeded and cannot be created here. */
    public function create(Request $request, AdminUser $actor, array $data): NotificationTemplate
    {
        return DB::transaction(function () use ($request, $actor, $data): NotificationTemplate {
            $template = new NotificationTemplate([
                'channel' => 'in_app',
                'kind' => NotificationTemplate::KIND_CAMPAIGN,
                'category' => $data['category'] ?? 'custom',
                'purpose' => $data['purpose'] ?? NotificationTemplate::PURPOSE_PROMOTIONAL,
                'enabled' => $data['enabled'] ?? true,
                'created_by_admin_id' => $actor->id,
                'updated_by_admin_id' => $actor->id,
            ]);
            $this->fillAndSave($template, $this->content($data));

            app(AdminAuditService::class)->record(
                $request, 'notification_templates.created', 'succeeded', $actor,
                NotificationTemplate::class, $template->id, $data['reason'], null, $this->auditValues($template),
            );

            return $template;
        });
    }

    /** Edits a template. An automatic one keeps its key, kind and purpose, and its switches stay on the automatic page. */
    public function update(Request $request, AdminUser $actor, NotificationTemplate $template, array $data): NotificationTemplate
    {
        return DB::transaction(function () use ($request, $actor, $template, $data): NotificationTemplate {
            $locked = NotificationTemplate::query()->lockForUpdate()->findOrFail($template->id);
            $before = $this->auditValues($locked);
            $attributes = $this->content($data) + ['updated_by_admin_id' => $actor->id];
            if ($locked->kind !== NotificationTemplate::KIND_AUTOMATIC) {
                foreach (['category', 'purpose', 'enabled'] as $field) {
                    if (array_key_exists($field, $data) && $data[$field] !== null) {
                        $attributes[$field] = $data[$field];
                    }
                }
            }
            $this->fillAndSave($locked, $attributes);

            app(AdminAuditService::class)->record(
                $request, 'notification_templates.updated', 'succeeded', $actor,
                NotificationTemplate::class, $locked->id, $data['reason'], $before, $this->auditValues($locked),
            );

            return $locked;
        });
    }

    /** A copy as a new, disabled campaign template (also from an automatic one: the copy is a normal campaign template). */
    public function duplicate(Request $request, AdminUser $actor, NotificationTemplate $source, string $reason): NotificationTemplate
    {
        return DB::transaction(function () use ($request, $actor, $source, $reason): NotificationTemplate {
            $copy = new NotificationTemplate([
                'channel' => 'in_app',
                'kind' => NotificationTemplate::KIND_CAMPAIGN,
                'category' => $source->category,
                'purpose' => $source->purpose,
                'enabled' => false,
                'created_by_admin_id' => $actor->id,
                'updated_by_admin_id' => $actor->id,
                'sort_order' => 0,
            ]);
            $copy->fill([
                'title' => Str::limit($source->title.' (copy)', 160, ''),
                'message' => $source->message,
                'title_boys' => $source->title_boys,
                'message_boys' => $source->message_boys,
                'title_girls' => $source->title_girls,
                'message_girls' => $source->message_girls,
                'deep_link' => $source->deep_link,
                'image_path' => $source->image_path,
                'placeholders' => $source->placeholders,
            ]);
            $copy->save();

            app(AdminAuditService::class)->record(
                $request, 'notification_templates.duplicated', 'succeeded', $actor,
                NotificationTemplate::class, $copy->id, $reason, ['source_id' => $source->id], $this->auditValues($copy),
            );

            return $copy;
        });
    }

    /** Selectable or not, for a campaign template. The switches of an automatic type are on the automatic page. */
    public function toggle(Request $request, AdminUser $actor, NotificationTemplate $template, string $reason): NotificationTemplate
    {
        $this->assertCampaign($template, 'An automatic notification is switched on or off on the Automatic notifications page.');

        return DB::transaction(function () use ($request, $actor, $template, $reason): NotificationTemplate {
            $locked = NotificationTemplate::query()->lockForUpdate()->findOrFail($template->id);
            $before = ['enabled' => $locked->enabled];
            $locked->forceFill(['enabled' => ! $locked->enabled, 'updated_by_admin_id' => $actor->id])->save();

            app(AdminAuditService::class)->record(
                $request, 'notification_templates.toggled', 'succeeded', $actor,
                NotificationTemplate::class, $locked->id, $reason, $before, ['enabled' => $locked->enabled],
            );

            return $locked;
        });
    }

    /** Soft delete. Campaigns already sent keep their copy of the content. */
    public function delete(Request $request, AdminUser $actor, NotificationTemplate $template, string $reason): void
    {
        $this->assertCampaign($template, 'An automatic notification cannot be deleted. Edit it or switch it off instead.');

        DB::transaction(function () use ($request, $actor, $template, $reason): void {
            $before = $this->auditValues($template);
            $template->delete();

            app(AdminAuditService::class)->record(
                $request, 'notification_templates.deleted', 'succeeded', $actor,
                NotificationTemplate::class, $template->id, $reason, $before, null,
            );
        });
    }

    private function assertCampaign(NotificationTemplate $template, string $message): void
    {
        if ($template->kind === NotificationTemplate::KIND_AUTOMATIC) {
            throw ValidationException::withMessages(['template' => $message]);
        }
    }

    /**
     * The content columns present in the request. A key that is missing keeps the
     * stored value; an explicit null clears it (a variant, the image or the deep link).
     *
     * @return array<string, mixed>
     */
    private function content(array $data): array
    {
        $values = [];
        foreach (self::CONTENT_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $values[$field] = $data[$field];
            }
        }

        return $values;
    }

    /** Saves the template with its `{placeholders}` read from all of its texts. */
    private function fillAndSave(NotificationTemplate $template, array $attributes): void
    {
        $template->fill($attributes);
        $text = '';
        foreach (['title', 'message', 'title_boys', 'message_boys', 'title_girls', 'message_girls'] as $field) {
            $text .= ' '.(string) $template->getAttribute($field);
        }
        $template->placeholders = self::placeholdersIn($text);
        $template->save();
    }

    private function auditValues(Model $template): array
    {
        return [
            'channel' => $template->getAttribute('channel'),
            'kind' => $template->getAttribute('kind'),
            'category' => $template->getAttribute('category'),
            'purpose' => $template->getAttribute('purpose'),
            'enabled' => $template->getAttribute('enabled'),
            'deep_link' => $template->getAttribute('deep_link'),
            'has_image' => $template->getAttribute('image_path') !== null,
            'title' => $template->getAttribute('title'),
            'content_length' => mb_strlen((string) $template->getAttribute('message')),
            'content_fingerprint' => hash('sha256', implode("\0", [
                $template->getAttribute('title'), $template->getAttribute('message'),
                $template->getAttribute('title_boys'), $template->getAttribute('message_boys'),
                $template->getAttribute('title_girls'), $template->getAttribute('message_girls'),
            ])),
        ];
    }
}
