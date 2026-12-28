<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Models\User;
use App\Models\UserAgreementAcceptance;
use App\Services\Legal\LegalDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\RegistrationFixtures;
use Tests\TestCase;

final class RegistrationTermsTest extends TestCase
{
    use RefreshDatabase;
    use RegistrationFixtures;

    public function test_a_ticked_sign_up_records_both_documents(): void
    {
        $this->register('+919876543211', ['terms_accepted' => true])->assertCreated()
            ->assertJsonPath('user.member_terms.status', 'accepted');

        $rows = UserAgreementAcceptance::query()->get()->keyBy('agreement');
        $this->assertCount(2, $rows);
        $this->assertSame(config('legal.member_terms.terms_of_service'), $rows['terms_of_service']->version);
        $this->assertSame(config('legal.member_terms.community_guidelines'), $rows['community_guidelines']->version);
        $this->assertSame(app(LegalDocumentService::class)->memberTermsHash('terms-of-service'), $rows['terms_of_service']->document_sha256);
        $this->assertSame('app', $rows['terms_of_service']->channel);
    }

    public function test_an_old_client_that_sends_nothing_records_nothing(): void
    {
        $this->register('+919876543212')->assertCreated()->assertJsonPath('user.member_terms.status', 'required');

        $this->assertDatabaseCount('user_agreement_acceptances', 0);
    }

    public function test_an_unticked_box_is_refused(): void
    {
        $this->register('+919876543213', ['terms_accepted' => false])->assertUnprocessable()->assertJsonValidationErrors('terms_accepted');

        $this->assertSame(0, User::query()->count());
    }
}
