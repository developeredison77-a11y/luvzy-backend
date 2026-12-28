<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\UserReport;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class OfflineMeetingReportTest extends TestCase
{
    use RefreshDatabase;
    use ReportTestSupport;

    public function test_a_paid_meeting_report_is_high_priority_in_the_ordinary_queue(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $this->actingAs($this->member('boy'))->postJson('/api/v1/safety/reports', [
            'user_id' => $this->member('girl')->id, 'category' => 'offline_meeting_solicitation',
        ])->assertCreated();

        $report = UserReport::query()->sole();
        $this->assertSame('high', $report->priority);
        $this->assertFalse($report->is_sensitive);
        $this->actingAsAdmin($this->admin('content-moderator'));
        $this->get('/admin/reports')->assertOk()->assertInertia(fn ($page) => $page->where('reports.total', 1)->where('reports.data.0.id', $report->id));
    }
}
