<?php

declare(strict_types=1);

namespace App\Services\Legal;

use App\Events\AdminUsersUpdated;
use App\Events\MemberPageUpdated;
use App\Models\User;
use App\Models\UserAgreementAcceptance;
use App\Services\Admin\AdminMemberPageUpdates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Host Terms & Conditions consent for girls ("hosts"). A girl must have accepted the CURRENT version (config
 * `legal.host_terms`) to use the member features; boys are never asked. Acceptances are recorded once per
 * (user, agreement, version) and never changed, so a version bump makes every host accept again.
 */
final class HostTermsService
{
    public const AGREEMENT = UserAgreementAcceptance::AGREEMENT_HOST_TERMS;

    public function __construct(private readonly LegalDocumentService $documents) {}

    /** Same "girl" predicate as the verification gate (User::isAwaitingVerification). */
    public function appliesTo(User $user): bool
    {
        return $user->isGirlAccount();
    }

    public function currentVersion(): string
    {
        return (string) config('legal.host_terms.version');
    }

    public function hasAcceptedCurrent(User $user): bool
    {
        return UserAgreementAcceptance::query()
            ->where('user_id', $user->getKey())
            ->where('agreement', self::AGREEMENT)
            ->where('version', $this->currentVersion())
            ->exists();
    }

    /** Whether she ever accepted `$version` or a later one; versions are 'YYYY-MM-DD', so they sort as strings. */
    public function hasAcceptedVersionAtLeast(User $user, string $version): bool
    {
        return UserAgreementAcceptance::query()
            ->where('user_id', $user->getKey())
            ->where('agreement', self::AGREEMENT)
            ->where('version', '>=', $version)
            ->exists();
    }

    /** A host who has not accepted the current version: locked out of the member features until she does. */
    public function requiresAcceptance(User $user): bool
    {
        return $this->appliesTo($user) && ! $this->hasAcceptedCurrent($user);
    }

    /**
     * Limits a users query to members who may be offered to others as a host: not a girl who still has to accept.
     * (Used on queries that already only select girls.)
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function whereAcceptedCurrent(Builder $query): Builder
    {
        return $query->whereExists(fn ($accepted) => $accepted->selectRaw('1')->from('user_agreement_acceptances as host_terms')
            ->whereColumn('host_terms.user_id', 'users.id')
            ->where('host_terms.agreement', self::AGREEMENT)
            ->where('host_terms.version', $this->currentVersion()));
    }

    /**
     * Of these girl ids, the ones who have NOT accepted the current version (one query for the whole list, for cards
     * that must not offer chat or calls to a locked host).
     *
     * @param  array<int, int|string>  $girlIds
     * @return list<int>
     */
    public function lockedAmong(array $girlIds): array
    {
        $girlIds = array_values(array_unique(array_map('intval', $girlIds)));
        if ($girlIds === []) {
            return [];
        }

        $accepted = UserAgreementAcceptance::query()
            ->whereIn('user_id', $girlIds)
            ->where('agreement', self::AGREEMENT)
            ->where('version', $this->currentVersion())
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_diff($girlIds, $accepted));
    }

    /**
     * Null for a boy; for a host: `required` or `accepted` plus the current version and the latest version she
     * accepted (possibly an older one). Never includes the IP address or user agent.
     *
     * @return array{status: string, current_version: string, accepted_version: string|null, accepted_at: string|null}|null
     */
    public function status(User $user): ?array
    {
        if (! $this->appliesTo($user)) {
            return null;
        }

        $current = $this->currentVersion();
        // One row per version at most, so this stays tiny; newest first.
        $rows = UserAgreementAcceptance::query()
            ->where('user_id', $user->getKey())
            ->where('agreement', self::AGREEMENT)
            ->orderByDesc('accepted_at')
            ->orderByDesc('id')
            ->get(['id', 'version', 'accepted_at']);

        $currentRow = $rows->firstWhere('version', $current);
        $shown = $currentRow ?? $rows->first();

        return [
            'status' => $currentRow !== null ? 'accepted' : 'required',
            'current_version' => $current,
            'accepted_version' => $shown?->version,
            'accepted_at' => $shown?->accepted_at?->toIso8601String(),
        ];
    }

    /**
     * Records that the signed-in host accepted `$version`, which must be the current one. Idempotent: a repeat (or a
     * concurrent double submit) returns the existing record and changes nothing.
     *
     * The English text is binding and `document_sha256` is always the config hash.
     *
     * @throws HostTermsException
     */
    public function accept(User $user, Request $request, string $version): UserAgreementAcceptance
    {
        if (! $this->appliesTo($user)) {
            throw HostTermsException::notAHost();
        }
        if ($version !== $this->currentVersion()) {
            throw HostTermsException::outdated($this->currentVersion());
        }

        $find = fn (): ?UserAgreementAcceptance => UserAgreementAcceptance::query()
            ->where('user_id', $user->getKey())->where('agreement', self::AGREEMENT)->where('version', $version)->first();
        if ($existing = $find()) {
            return $existing;
        }

        // Defense in depth: never record consent to a hash the published English text does not produce.
        if (! $this->englishTextMatchesConfig()) {
            throw HostTermsException::unavailable();
        }

        try {
            // A single insert: atomic on its own, and a duplicate must not roll anything else back.
            $acceptance = UserAgreementAcceptance::query()->create([
                'user_id' => $user->getKey(),
                'agreement' => self::AGREEMENT,
                'version' => $version,
                'document_sha256' => config('legal.host_terms.sha256'),
                'accepted_at' => now(),
                'ip_address' => $request->ip(),
                'user_agent' => $this->userAgent($request),
                'channel' => $this->channel($request),
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent request recorded it first.
            return $find() ?? throw $exception;
        }

        // Tells her own pages (waiting page, locked screens) to re-read the account; sent after commit.
        event(new MemberPageUpdated((int) $user->getKey(), ['account']));
        AdminUsersUpdated::dispatch([$user->getKey()], ['host_terms']);
        // She just became listable, so boys' lists refresh. A realtime failure must not fail the committed acceptance.
        try {
            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes('girl', 'girl');
        } catch (Throwable $exception) {
            report($exception);
        }

        return $acceptance;
    }

    /** The English host-terms text members are shown (published English, catalogue file where unpublished) hashes to the config value. */
    private function englishTextMatchesConfig(): bool
    {
        try {
            $hash = $this->documents->currentEnglishHostTermsHash();
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return $hash !== null && hash_equals((string) config('legal.host_terms.sha256'), $hash);
    }

    /** `app` for a token (mobile app) request, `website` for the session (browser) one. */
    private function channel(Request $request): string
    {
        return $request->user()?->currentAccessToken() instanceof PersonalAccessToken ? 'app' : 'website';
    }

    private function userAgent(Request $request): ?string
    {
        // Browsers and bots can send bytes that are not valid UTF-8; scrub them so the insert cannot fail on them.
        $agent = trim(mb_scrub((string) $request->userAgent(), 'UTF-8'));

        return $agent === '' ? null : mb_substr($agent, 0, 500);
    }
}
