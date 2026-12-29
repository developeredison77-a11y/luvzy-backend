<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\WithdrawalPaymentProof;
use App\Models\WithdrawalRequest;
use App\Services\Media\ImageFormatSupport;
use App\Services\Media\MediaMetadataStripper;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/** Payment proof of a payout: a metadata-free image on the private disk, attached to an approved withdrawal. */
final class WithdrawalPaymentProofService
{
    public const MAX_PROOFS = 5;

    private const DISK = 'local';

    private const DIRECTORY = 'withdrawal-payment-proofs';

    /** Sniffed type => [accepted client extensions, stored mime]. */
    private const TYPES = [
        'jpeg' => [['jpg', 'jpeg'], 'image/jpeg'],
        'png' => [['png'], 'image/png'],
        'webp' => [['webp'], 'image/webp'],
    ];

    public function __construct(
        private readonly ImageFormatSupport $formats,
        private readonly MediaMetadataStripper $stripper,
        private readonly AdminAuditService $audit,
    ) {}

    public function upload(Request $request, AdminUser $actor, WithdrawalRequest $withdrawal, UploadedFile $file, string $note): WithdrawalPaymentProof
    {
        abort_unless($actor->hasPermission('withdrawals.execute'), 403);

        $type = self::TYPES[$this->formats->detect($file->getPathname())] ?? null;
        if ($type === null || ! in_array(strtolower($file->getClientOriginalExtension()), $type[0], true)) {
            throw ValidationException::withMessages(['proof' => 'Upload a JPEG, PNG or WebP image whose file name matches its content.']);
        }
        $originalHash = (string) hash_file('sha256', $file->getPathname());
        // Re-encoded before the locks (slow); EXIF and GPS data do not survive it.
        $image = $this->stripper->image($file->getPathname(), 'proof');
        $disk = Storage::disk(self::DISK);
        $directory = self::DIRECTORY.'/'.$withdrawal->getKey();
        $name = Str::uuid().'.'.$image->extension;
        $path = $directory.'/'.$name;

        try {
            $size = getimagesize($image->path);

            return DB::transaction(function () use ($request, $actor, $withdrawal, $note, $type, $originalHash, $image, $size, $disk, $directory, $name, $path): WithdrawalPaymentProof {
                $locked = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());
                if ($locked->status !== 'approved') {
                    throw ValidationException::withMessages(['proof' => 'A payment proof can only be added to an approved withdrawal that is not settled yet.']);
                }
                if ($locked->paymentProofs()->lockForUpdate()->count() >= self::MAX_PROOFS) {
                    throw ValidationException::withMessages(['proof' => 'This withdrawal already has '.self::MAX_PROOFS.' payment proofs.']);
                }
                // Best-effort hint only (two concurrent uploads can both pass). No lock: a gap lock on the hash index would
                // deadlock concurrent uploads to different withdrawals.
                if (WithdrawalPaymentProof::query()->where('original_sha256', $originalHash)->where('withdrawal_request_id', '!=', $locked->getKey())->exists()) {
                    throw ValidationException::withMessages(['proof' => 'This file is already the payment proof of another withdrawal.']);
                }
                // The file first: a row must never point at a file that was not written.
                if ($disk->putFileAs($directory, $image->file(), $name) === false) {
                    throw new RuntimeException('The payment proof could not be stored.');
                }

                $proof = new WithdrawalPaymentProof;
                $proof->forceFill([
                    'withdrawal_request_id' => $locked->getKey(),
                    'uploaded_by_admin_id' => $actor->getKey(),
                    'disk' => self::DISK,
                    'path' => $path,
                    'mime' => $type[1],
                    'extension' => $image->extension,
                    'size_bytes' => $image->size(),
                    'width' => $size[0],
                    'height' => $size[1],
                    'original_sha256' => $originalHash,
                    'stored_sha256' => (string) hash_file('sha256', $image->path),
                    'note' => $note,
                    'created_at' => now(),
                ])->save();
                $this->audit->record(
                    $request,
                    'withdrawals.payment_proof_uploaded',
                    'succeeded',
                    $actor,
                    WithdrawalRequest::class,
                    $locked->getKey(),
                    $note,
                    null,
                    ['payment_proof_id' => $proof->getKey(), 'mime' => $proof->mime, 'size_bytes' => $proof->size_bytes, 'stored_sha256' => $proof->stored_sha256],
                );

                return $proof;
            });
        } catch (Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        } finally {
            $image->discard();
        }
    }

    public function serve(Request $request, AdminUser $actor, WithdrawalRequest $withdrawal, WithdrawalPaymentProof $proof, bool $download): BinaryFileResponse
    {
        abort_unless($actor->hasPermission('withdrawals.execute'), 403);
        abort_unless($proof->withdrawal_request_id === (int) $withdrawal->getKey(), 404);
        $path = (string) $proof->path;
        abort_unless($proof->disk === self::DISK && str_starts_with($path, self::DIRECTORY.'/'.$withdrawal->getKey().'/') && ! str_contains($path, '..'), 404);
        $disk = Storage::disk(self::DISK);
        abort_unless($disk->exists($path), 404);

        $this->audit->record(
            $request,
            'withdrawals.payment_proof_viewed',
            'succeeded',
            $actor,
            WithdrawalRequest::class,
            $withdrawal->getKey(),
            null,
            null,
            ['payment_proof_id' => $proof->getKey(), 'download' => $download],
        );

        $filename = 'withdrawal-'.$withdrawal->getKey().'-proof-'.$proof->getKey().'.'.$proof->extension;

        return response()->file($disk->path($path), [
            'Content-Type' => $proof->mime,
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
