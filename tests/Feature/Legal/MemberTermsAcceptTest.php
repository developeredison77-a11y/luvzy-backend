<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Models\UserAgreementAcceptance;
use App\Services\Legal\LegalDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Concerns\CallFixtures;
use Tests\Feature\Concerns\MemberTermsFixtures;
use Tests\TestCase;

final class MemberTermsAcceptTest extends TestCase
{
    use CallFixtures;
    use MemberTermsFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        config(['legal.member_terms.enforce' => true]);
        RateLimiter::clear('member-terms-accept');
    }

    public function test_accepting_the_current_versions_records_both_documents_once(): void
    {
        $boy = $this->boy();
        $this->actingAs($boy)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.member_terms.status', 'required');
        $this->assertDatabaseCount('user_agreement_acceptances', 0);

        foreach (range(1, 2) as $attempt) {
            $this->withHeaders(['User-Agent' => 'LuvzyTest/1.0'])->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
                ->postJson('/api/v1/legal/acceptance', $this->versions())
                ->assertOk()->assertJsonPath('member_terms.status', 'accepted');
        }

        $rows = UserAgreementAcceptance::query()->where('user_id', $boy->id)->get()->keyBy('agreement');
        $this->assertCount(2, $rows);
        $documents = app(LegalDocumentService::class);
        $this->assertSame($documents->memberTermsHash('terms-of-service'), $rows['terms_of_service']->document_sha256);
        $this->assertSame($documents->memberTermsHash('community-guidelines'), $rows['community_guidelines']->document_sha256);
        $this->assertSame('203.0.113.7', $rows['terms_of_service']->ip_address);
        $this->assertSame('LuvzyTest/1.0', $rows['terms_of_service']->user_agent);
    }

    public function test_an_outdated_version_is_422_and_records_nothing(): void
    {
        $this->actingAs($this->boy())->postJson('/api/v1/legal/acceptance', ['terms_of_service_version' => '2000-01-01'] + $this->versions())
            ->assertUnprocessable()
            ->assertJsonPath('code', 'terms_outdated')
            ->assertJsonPath('member_terms.status', 'required');
        $this->assertDatabaseCount('user_agreement_acceptances', 0);
    }

    public function test_a_girl_waiting_for_verification_may_accept(): void
    {
        $girl = $this->girl(attributes: ['is_verified' => false]);

        $this->actingAs($girl)->postJson('/api/v1/legal/acceptance', $this->versions())->assertOk();
    }

    /** @return array<string, string> */
    private function versions(): array
    {
        return [
            'terms_of_service_version' => config('legal.member_terms.terms_of_service'),
            'community_guidelines_version' => config('legal.member_terms.community_guidelines'),
        ];
    }
}
