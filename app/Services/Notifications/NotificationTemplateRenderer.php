<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Turns a template into inbox text: the boy or girl variant when the template has one, else the base text, with
 * `{placeholder}` values filled in. A blank text falls back to the caller's lang keys, then to the catalog default.
 */
final class NotificationTemplateRenderer
{
    private const MAX_VALUE_LENGTH = 60;

    /**
     * @param  array<string, scalar|null>  $vars  values for the `{name}` placeholders
     * @param  array{title?: string, message?: string}  $fallback  lang keys used when the template text is blank (they take `:name` params from $vars)
     * @return array{title: string, message: string}
     */
    public function render(?Model $template, ?string $accountType, array $vars = [], array $fallback = [], ?string $key = null): array
    {
        $type = $accountType === null ? '' : mb_strtolower(trim($accountType));
        $title = $this->pick($template, 'title', $type);
        $message = $this->pick($template, 'message', $type);

        if ($title === '' && isset($fallback['title'])) {
            $title = MemberNotificationService::english($fallback['title'], $vars);
        }
        if ($message === '' && isset($fallback['message'])) {
            $message = MemberNotificationService::english($fallback['message'], $vars);
        }

        $catalog = $key !== null ? NotificationTemplateCatalog::find($key) : null;
        if ($title === '') {
            $title = $catalog['title'] ?? '';
        }
        if ($message === '') {
            $message = $catalog['message'] ?? '';
        }

        return ['title' => $this->fill($title, $vars), 'message' => $this->fill($message, $vars)];
    }

    /**
     * A campaign (or any model with the same title, message and boys/girls variant columns): the recipient's first name
     * fills `{name}`. Returns the inbox text of one member.
     *
     * @return array{title: string, message: string}
     */
    public function renderFor(Model $content, ?string $accountType, ?string $memberName): array
    {
        $first = $memberName === null ? '' : (string) (preg_split('/\s+/', trim($memberName))[0] ?? '');
        $text = $this->render($content, $accountType, ['name' => $first]);

        return [
            'title' => Str::limit(trim(strip_tags($text['title'])), 160, ''),
            'message' => Str::limit(trim(strip_tags($text['message'])), 500, ''),
        ];
    }

    private function pick(?Model $template, string $field, string $accountType): string
    {
        if ($template === null) {
            return '';
        }
        $variant = match ($accountType) {
            'boy' => trim((string) $template->getAttribute($field.'_boys')),
            'girl' => trim((string) $template->getAttribute($field.'_girls')),
            default => '',
        };

        return $variant !== '' ? $variant : trim((string) $template->getAttribute($field));
    }

    /** @param  array<string, scalar|null>  $vars */
    private function fill(string $text, array $vars): string
    {
        $filled = preg_replace_callback('/\{(\w+)\}/', function (array $match) use ($vars): string {
            $value = $vars[$match[1]] ?? null;

            return is_scalar($value) ? Str::limit(trim(strip_tags((string) $value)), self::MAX_VALUE_LENGTH, '') : '';
        }, $text) ?? $text;

        return trim((string) preg_replace('/\s{2,}/', ' ', $filled));
    }
}
