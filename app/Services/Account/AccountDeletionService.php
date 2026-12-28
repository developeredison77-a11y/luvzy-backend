<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Events\MemberSessionEnded;
use App\Jobs\EraseDeletedAccount;
use App\Models\AccountDeletion;
use App\Models\AccountReregistrationBlock;
use App\Models\CallSession;
use App\Models\StoryReport;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserReport;
use App\Models\UserStatusHistory;
use App\Models\WithdrawalRequest;
use App\Services\Admin\AdminMemberPageUpdates;
use App\Services\Auth\MemberSessionTerminator;
use App\Services\Calls\CallService;
use App\Services\HostWithdrawalService;
use App\Support\Auth\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Deletes a member's account on her own request, from the app (`app`), from the signed-out website page (`website`,
 * proven by an SMS code) or for an account closed by the old flow (`legacy`). Immediate and permanent: the row turns
 * into a `deleted` tombstone with no phone or sign-in, and EraseDeletedAccount erases the personal data right after.
 * Financial records are kept and no balance changes. Ending the web session of the current request is the caller's job.
 */
final class AccountDeletionService
{
    /** Statuses a member may delete from (a suspended member can still delete her account). */
    public const DELETABLE_STATUSES = ['active', 'suspended'];

    public function __construct(private readonly CallService $calls) {}

    /**
     * @throws ValidationException when a call is in progress or a withdrawal is pending (field `account`)
     * @throws AccountAlreadyClosed when the account is already deleted (checked under the row lock)
     */
    public function close(User $user, string $reason, string $source): void
    {
        $reason = trim(strip_tags($reason));

        // Settle expired rings / lost connections first so a stale "ringing" row cannot block closing.
        $this->calls->history($user, 1);

        DB::transaction(function () use ($user, $reason, $source): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            if (! in_array($locked->status, self::DELETABLE_STATUSES, true)) {
                throw new AccountAlreadyClosed;
            }

            $inCall = CallSession::query()
                ->whereIn('status', CallSession::ACTIVE_STATUSES)
                ->where(fn ($query) => $query->where('caller_id', $locked->getKey())->orWhere('callee_id', $locked->getKey()))
                ->exists();
            if ($inCall) {
                throw ValidationException::withMessages(['account' => __('errors.account.close_in_call')]);
            }

            $pendingWithdrawal = WithdrawalRequest::query()
                ->where('user_id', $locked->getKey())
                ->whereIn('status', HostWithdrawalService::RESERVED_STATUSES)
                ->exists();
            if ($pendingWithdrawal) {
                throw ValidationException::withMessages(['account' => __('errors.account.close_withdrawal_pending')]);
            }

            // Deleting must not escape a ban or evidence: an unresolved serious report counts like an admin suspension.
            $violation = $this->suspendedByAdmin($locked) || $this->hasOpenSevereReport($locked);
            $deletion = AccountDeletion::query()->create([
                'user_id' => $locked->getKey(),
                'source' => $source,
                'reason' => $reason === '' ? null : $reason,
                'violation' => $violation,
                'completed_steps' => [],
                'requested_at' => now(),
                'retain_until' => now()->addDays((int) config('legal.retention.moderation_days', 180)),
            ]);
            // No member free text here: this row outlives the erasure.
            UserStatusHistory::query()->create([
                'user_id' => $locked->getKey(),
                'admin_user_id' => null,
                'from_status' => $locked->status,
                'to_status' => User::STATUS_DELETED,
                'reason' => 'Member requested account deletion.',
            ]);

            // Everything keyed by the phone or email has to go while they are still known.
            $phone = $locked->phone_number;
            if ($violation && $phone !== null) {
                AccountReregistrationBlock::query()->create([
                    'phone_hash' => PhoneNumber::fingerprint($phone),
                    'account_deletion_id' => $deletion->getKey(),
                    'reason' => AccountReregistrationBlock::REASON_VIOLATION,
                    'blocked_until' => now()->addDays((int) config('legal.retention.reregistration_block_days', 180)),
                ]);
            }
            // A confirmed minor, or a member whose admin-changed date awaiting review shows under 18, cannot come back with
            // the same number before the 18th birthday (India date).
            if ($phone !== null && ($locked->ageCheck() === 'restricted' || $this->heldUnderageBirthDate($locked))) {
                AccountReregistrationBlock::query()->create([
                    'phone_hash' => PhoneNumber::fingerprint($phone),
                    'account_deletion_id' => $deletion->getKey(),
                    'reason' => AccountReregistrationBlock::REASON_AGE_RESTRICTED,
                    'blocked_until' => Carbon::parse($locked->profile->date_of_birth->toDateString(), 'Asia/Kolkata')->addYears(18)->utc(),
                ]);
            }
            DB::table('website_login_otp_challenges')
                ->where(function ($query) use ($locked, $phone): void {
                    $query->where('user_id', $locked->getKey());
                    if ($phone !== null) {
                        $query->orWhere('phone_hash', PhoneNumber::fingerprint($phone));
                    }
                })
                ->delete();
            if ($locked->email !== null) {
                DB::table('password_reset_tokens')->where('email', $locked->email)->delete();
            }

            $locked->forceFill(['status' => User::STATUS_DELETED, 'phone_number' => null, 'phone_verified_at' => null])->save();
            $locked->tokens()->delete();
        });

        Log::info('Member account deleted on request.', ['user_id' => $user->getKey(), 'source' => $source]);

        // Members of the other role must stop seeing this member at once. A realtime failure must not leave the account signed in.
        try {
            $user->loadMissing('profile');
            $type = $user->profile?->account_type;
            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes($type, $type);
        } catch (Throwable $exception) {
            report($exception);
        }

        // The closing already told the other role's pages (above), so going offline does not repeat that hint.
        app(MemberSessionTerminator::class)->revoke($user, announceToAudience: false);

        // Other open devices get the realtime sign-out. defer() runs this at request termination (after the response
        // under FPM). The deleting client also receives the push and ignores it.
        defer(static fn () => app(MemberSessionTerminator::class)->terminateAfterCommit($user, MemberSessionEnded::CODE_ACCOUNT_INACTIVE));

        try {
            EraseDeletedAccount::dispatch((int) $user->getKey());
        } catch (Throwable $exception) {
            // The account is already unusable; accounts:resume-erasures runs the erasure again.
            Log::error('Account erasure could not be started.', ['user_id' => $user->getKey(), 'exception' => $exception::class]);
        }
    }

    private function heldUnderageBirthDate(User $user): bool
    {
        $profile = $user->profile;

        return $profile?->date_of_birth_confirmation_source === UserProfile::DOB_SOURCE_ADMIN_EDIT
            && $profile->date_of_birth !== null
            && $profile->date_of_birth->toDateString() > UserProfile::adultCutoff();
    }

    private function hasOpenSevereReport(User $user): bool
    {
        return UserReport::query()->openSevere()->where('reported_user_id', $user->getKey())->exists()
            || StoryReport::query()->openSevere()->whereHas('story', fn ($story) => $story->where('user_id', $user->getKey()))->exists();
    }

    /** Suspended now, and the latest suspension was an administrator's decision. */
    private function suspendedByAdmin(User $user): bool
    {
        if ($user->status !== 'suspended') {
            return false;
        }

        return UserStatusHistory::query()
            ->where('user_id', $user->getKey())
            ->where('to_status', 'suspended')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->value('admin_user_id') !== null;
    }
}
