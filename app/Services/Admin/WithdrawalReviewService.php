<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\WithdrawalRequest;
use App\Models\WithdrawalStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WithdrawalReviewService
{
    public function transition(Request $request, AdminUser $actor, WithdrawalRequest $withdrawal, string $to, string $reason): WithdrawalRequest
    {
        if ($to === 'approved' && ! $actor->hasPermission('withdrawals.approve')) {
            abort(403);
        }

        return DB::transaction(function () use ($request, $actor, $withdrawal, $to, $reason): WithdrawalRequest {
            $locked = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());
            if ($locked->status !== 'pending' || ! in_array($to, ['approved', 'rejected'], true)) {
                throw ValidationException::withMessages(['status' => 'This withdrawal request cannot transition from its current status.']);
            }

            $before = ['status' => $locked->status];
            $locked->forceFill([
                'status' => $to,
                'reviewed_by_admin_id' => $actor->getKey(),
                'reviewed_at' => now(),
                'review_reason' => $reason,
            ])->save();
            WithdrawalStatusHistory::query()->create([
                'withdrawal_request_id' => $locked->getKey(),
                'admin_user_id' => $actor->getKey(),
                'from_status' => $before['status'],
                'to_status' => $to,
                'reason' => $reason,
            ]);
            app(AdminAuditService::class)->record(
                $request,
                'withdrawals.'.($to === 'approved' ? 'approved' : 'rejected'),
                'succeeded',
                $actor,
                WithdrawalRequest::class,
                $locked->getKey(),
                $reason,
                $before,
                ['status' => $to],
            );

            return $locked;
        });
    }
}
