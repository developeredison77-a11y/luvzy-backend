<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\MemberSessionPayload;
use App\Services\Auth\MemberSessionTerminator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Rows are written by Laravel's own session store, so the reader is proven against the real storage format. */
final class MemberSessionPayloadTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{bool, string}> */
    public static function formats(): array
    {
        return [
            'encrypted php' => [true, 'php'],
            'encrypted json' => [true, 'json'],
            'plain php' => [false, 'php'],
            'plain json' => [false, 'json'],
        ];
    }

    #[DataProvider('formats')]
    public function test_reads_revokes_and_lists_a_real_session_row(bool $encrypt, string $serialization): void
    {
        config(['session.driver' => 'database', 'session.encrypt' => $encrypt, 'session.serialization' => $serialization]);
        $member = User::factory()->create();
        $other = User::factory()->create();

        $id = $this->writeRow($member->id);
        $adminLikeId = $this->writeRow($other->id, 'login_admin_abc');

        $payload = (string) DB::table('sessions')->where('id', $id)->value('payload');
        $this->assertSame($member->id, MemberSessionPayload::memberId($payload));
        $this->assertContains($member->id, MemberSessionPayload::liveMemberIds(time() - 60));
        $this->assertNotContains($other->id, MemberSessionPayload::liveMemberIds(time() - 60));

        app(MemberSessionTerminator::class)->revoke($member);

        $this->assertFalse(DB::table('sessions')->where('id', $id)->exists());
        $this->assertTrue(DB::table('sessions')->where('id', $adminLikeId)->exists());
    }

    private function writeRow(int $userId, ?string $key = null): string
    {
        $sessionId = Str::random(40);
        app('session')->forgetDrivers();
        $store = app('session')->driver();
        $store->setId($sessionId);
        $store->start();
        $store->put($key ?? Auth::guard('web')->getName(), $userId);
        $store->save();
        DB::table('sessions')->where('id', $sessionId)->update(['user_id' => $userId]);
        app('session')->forgetDrivers();

        return $sessionId;
    }
}
