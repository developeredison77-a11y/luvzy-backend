<?php

declare(strict_types=1);

namespace App\Services\Legal;

use App\Events\MemberPageUpdated;
use App\Models\User;
use App\Models\UserAgreementAcceptance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Consent of every member (boys and girls) to the Terms of Service and Community Guidelines. Both current versions
 * (config `legal.member_terms`) must be accepted. Acceptances are recorded once per (user, agreement, version), never
 * changed, and only when the member explicitly asks: nothing is accepted on their behalf.
 */
final class MemberTermsService
{
    /** agreement => document name */
    private const AGREEMENTS = [
        UserAgreementAcceptance::AGREEMENT_TERMS_OF_SERVICE => 'terms-of-service',
        UserAgreementAcceptance::AGREEMENT_COMMUNITY_GUIDELINES => 'community-guidelines',
    ];

    public function __construct(private readonly LegalDocumentService $documents) {}

    /** Off only for tests and staged rollouts; security:check-deployment fails a production deployment that has it off. */
    public function enforced(): bool
    {
        return (bool) config('legal.member_terms.enforce', true);
    }

    public function currentVersion(string $agreement): string
    {
        return (string) config('legal.member_terms.'.$agreement);
    }

    /** The member may not create content or start contact until they accept. Always false while enforcement is off. */
    public function requiresAcceptance(User $user): bool
    {
        return $this->enforced() && $this->status($user)['status'] === 'required';
    }

    /**
     * Limits a users query to members who have accepted both current versions (no-op while enforcement is off).
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function whereAcceptedCurrent(Builder $query): Builder
    {
        if (! $this->enforced()) {
            return $query;
        }
        foreach (array_keys(self::AGREEMENTS) as $agreement) {
            $query->whereExists(fn ($accepted) => $accepted->selectRaw('1')->from('user_agreement_acceptances as member_terms')
                ->whereColumn('member_terms.user_id', 'users.id')
                ->where('member_terms.agreement', $agreement)
                ->where('member_terms.version', $this->currentVersion($agreement)));
        }

        return $query;
    }

    /**
     * Of these member ids, the ones enforcement currently treats as not accepted (one query per agreement).
     *
     * @param  array<int, int|string>  $userIds
     * @return list<int>
     */
    public function lockedAmong(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if (! $this->enforced() || $userIds === []) {
            return [];
        }
        $accepted = $this->whereAcceptedCurrent(User::query()->whereIn('id', $userIds))->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return array_values(array_diff($userIds, $accepted));
    }

    /**
     * @return array{status: string, terms_of_service: array{current_version: string, accepted_version: string|null}, community_guidelines: array{current_version: string, accepted_version: string|null}}
     */
    public function status(User $user): array
    {
        // One row per agreement and version, so this stays tiny; newest first.
        $rows = UserAgreementAcceptance::query()
            ->where('user_id', $user->getKey())
            ->whereIn('agreement', array_keys(self::AGREEMENTS))
            ->orderByDesc('accepted_at')
            ->orderByDesc('id')
            ->get(['id', 'agreement', 'version']);

        $status = ['status' => 'accepted'];
        foreach (array_keys(self::AGREEMENTS) as $agreement) {
            $current = $this->currentVersion($agreement);
            $own = $rows->where('agreement', $agreement);
            $currentRow = $own->firstWhere('version', $current);
            if ($currentRow === null) {
                $status['status'] = 'required';
            }
            $status[$agreement] = ['current_version' => $current, 'accepted_version' => ($currentRow ?? $own->first())?->version];
        }

        return $status;
    }

    public function isCurrent(string $termsOfServiceVersion, string $communityGuidelinesVersion): bool
    {
        return $termsOfServiceVersion === $this->currentVersion(UserAgreementAcceptance::AGREEMENT_TERMS_OF_SERVICE)
            && $communityGuidelinesVersion === $this->currentVersion(UserAgreementAcceptance::AGREEMENT_COMMUNITY_GUIDELINES);
    }

    /**
     * Records that the member accepted both CURRENT versions (the caller has checked the request names them).
     * Idempotent: an existing record is kept as it is.
     */
    public function record(User $user, Request $request, ?string $channel = null): void
    {
        $channel ??= $request->user()?->currentAccessToken() instanceof PersonalAccessToken ? 'app' : 'website';
        // Browsers and bots can send bytes that are not valid UTF-8; scrub them so the insert cannot fail on them.
        $agent = trim(mb_scrub((string) $request->userAgent(), 'UTF-8'));
        $created = false;

        foreach (self::AGREEMENTS as $agreement => $document) {
            $key = ['user_id' => $user->getKey(), 'agreement' => $agreement, 'version' => $this->currentVersion($agreement)];
            if (UserAgreementAcceptance::query()->where($key)->exists()) {
                continue;
            }
            try {
                UserAgreementAcceptance::query()->create($key + [
                    'document_sha256' => $this->documents->memberTermsHash($document),
                    'accepted_at' => now(),
                    'ip_address' => $request->ip(),
                    'user_agent' => $agent === '' ? null : mb_substr($agent, 0, 500),
                    'channel' => $channel,
                ]);
                $created = true;
            } catch (UniqueConstraintViolationException) {
                // A concurrent request recorded it first.
            }
        }

        if ($created) {
            // Tells the member's own open pages to re-read the account; sent after commit.
            event(new MemberPageUpdated((int) $user->getKey(), ['account']));
        }
    }
}
