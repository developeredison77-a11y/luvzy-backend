<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One member accepting one version of a legal document. Append-only consent evidence: written once by
 * HostTermsService, never updated or deleted by application code. The IP address and user agent are evidence for
 * the company only and are hidden from every serialization.
 */
final class UserAgreementAcceptance extends Model
{
    public const AGREEMENT_HOST_TERMS = 'host_terms';

    public const AGREEMENT_TERMS_OF_SERVICE = 'terms_of_service';

    public const AGREEMENT_COMMUNITY_GUIDELINES = 'community_guidelines';

    // Filled only by the service from the authenticated request and config, never from request input.
    protected $fillable = ['user_id', 'agreement', 'version', 'document_sha256', 'accepted_at', 'ip_address', 'user_agent', 'channel', 'locale', 'translation_version'];

    protected $hidden = ['ip_address', 'user_agent'];

    protected static function booted(): void
    {
        self::updating(static function (): never {
            throw new LogicException('Agreement acceptances are append-only.');
        });
        self::deleting(static function (): never {
            throw new LogicException('Agreement acceptances are append-only.');
        });
    }

    protected function casts(): array
    {
        return ['accepted_at' => 'immutable_datetime', 'translation_version' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
