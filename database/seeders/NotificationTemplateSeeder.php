<?php

namespace Database\Seeders;

use App\Models\NotificationTemplate;
use App\Services\Notifications\NotificationTemplateCatalog;
use Illuminate\Database\Seeder;

/**
 * Creates the 46 default notification templates by key. A template that already exists (including a soft-deleted
 * one) is never touched, so admin edits and deletions survive every re-run.
 */
class NotificationTemplateSeeder extends Seeder
{
    public function run(): void
    {
        foreach (NotificationTemplateCatalog::all() as $entry) {
            NotificationTemplate::withTrashed()->firstOrCreate(
                ['key' => $entry['key']],
                [
                    'channel' => 'in_app',
                    'title' => $entry['title'],
                    'message' => $entry['message'],
                    'category' => $entry['category'],
                    'kind' => $entry['kind'],
                    'purpose' => $entry['purpose'],
                    'enabled' => true,
                    'boys_enabled' => true,
                    'girls_enabled' => true,
                    'deep_link' => $entry['deep_link'],
                    'placeholders' => $entry['placeholders'],
                    'sort_order' => $entry['sort_order'],
                ],
            );
        }
    }
}
