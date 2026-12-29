<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\AdminUser;
use App\Models\WithdrawalPaymentProof;
use App\Models\WithdrawalRequest;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** A stored payment proof, which marking a payout paid requires. */
trait WithdrawalProofFixtures
{
    private bool $proofDiskFaked = false;

    protected function paymentProof(WithdrawalRequest $withdrawal, ?AdminUser $by = null): WithdrawalPaymentProof
    {
        // Faked once: faking again would delete the proofs already written.
        if (! $this->proofDiskFaked) {
            Storage::fake('local');
            $this->proofDiskFaked = true;
        }
        $path = 'withdrawal-payment-proofs/'.$withdrawal->getKey().'/'.Str::uuid().'.png';
        Storage::disk('local')->put($path, 'fixture-proof');

        $proof = new WithdrawalPaymentProof;
        $proof->forceFill([
            'withdrawal_request_id' => $withdrawal->getKey(), 'uploaded_by_admin_id' => $by?->getKey(), 'disk' => 'local', 'path' => $path,
            'mime' => 'image/png', 'extension' => 'png', 'size_bytes' => 13, 'width' => 1, 'height' => 1,
            'original_sha256' => hash('sha256', $path), 'stored_sha256' => hash('sha256', 'fixture-proof'), 'note' => 'Fixture payment proof.', 'created_at' => now(),
        ])->save();

        return $proof;
    }
}
