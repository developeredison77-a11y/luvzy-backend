<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserReport;
use App\Services\Admin\ProfileImageReviewService;
use App\Services\Admin\UserReportReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InAppNotificationRulesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function decisions(): array
    {
        return ['boy approved' => ['boy', 'approved'], 'girl approved' => ['girl', 'approved'], 'boy rejected' => ['boy', 'rejected'], 'girl rejected' => ['girl', 'rejected']];
    }

    #[DataProvider('decisions')]
    public function test_profile_photo_decision_notifies_the_member_once(string $type, string $decision): void
    {
        Storage::fake('local');
        $member = $this->member($type);
        $member->forceFill([
            'pending_profile_image_path' => 'user-profile-images/'.$member->id.'/submissions/new.jpg',
            'profile_image_moderation_status' => 'pending',
        ])->save();

        app(ProfileImageReviewService::class)->decide(Request::create('/'), $this->admin(), $member, $decision, 'Face is not clearly visible.');

        $rows = DB::table('user_notifications')->where('user_id', $member->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('profile_photo.'.$decision, $rows[0]->type);
        $this->assertSame(['path' => '/profile'], json_decode($rows[0]->data, true));
        if ($decision === 'rejected') {
            $this->assertSame('Reason: Face is not clearly visible.', $rows[0]->message);
        }
    }

    public function test_report_resolution_notifies_the_reporter_but_internal_moves_do_not(): void
    {
        $reporter = $this->member('boy');
        $reported = $this->member('girl');
        $report = UserReport::query()->create(['reporter_user_id' => $reporter->id, 'reported_user_id' => $reported->id, 'category' => 'spam']);
        $service = app(UserReportReviewService::class);
        $admin = $this->admin();

        $service->transition(Request::create('/'), $admin, $report, 'under_review', 'Triage started.');
        $this->assertSame(0, DB::table('user_notifications')->count());

        $service->transition(Request::create('/'), $admin, $report, 'resolved', 'Action taken against the account.');
        $row = DB::table('user_notifications')->where('user_id', $reporter->id)->first();
        $this->assertSame('report.resolved', $row->type);
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $reported->id)->count());
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }

    private function admin(): AdminUser
    {
        return AdminUser::query()->create(['name' => 'Admin', 'email' => 'rules@example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
    }
}
