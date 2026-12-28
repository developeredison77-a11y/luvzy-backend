<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\User;
use App\Models\UserAgreementAcceptance;

trait MemberTermsFixtures
{
    protected function acceptMemberTerms(User $user, ?string $version = null): void
    {
        foreach ([UserAgreementAcceptance::AGREEMENT_TERMS_OF_SERVICE, UserAgreementAcceptance::AGREEMENT_COMMUNITY_GUIDELINES] as $agreement) {
            UserAgreementAcceptance::query()->create([
                'user_id' => $user->id,
                'agreement' => $agreement,
                'version' => $version ?? config('legal.member_terms.'.$agreement),
                'document_sha256' => str_repeat('0', 64),
                'accepted_at' => now(),
                'channel' => 'app',
            ]);
        }
    }
}
