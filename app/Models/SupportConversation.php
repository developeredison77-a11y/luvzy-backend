<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * A member's contact request (subject + chat with the LUVZY team). A member can have several.
 * Members see it by its `reference` (SR-XXXXXXXX), never by its id.
 */
final class SupportConversation extends Model
{
    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    /** Topics a member picks on /contact-us, with the label the website and admin show. */
    public const TOPICS = [
        'account' => 'Account',
        'coins' => 'Coins',
        'earnings' => 'Earnings',
        'host_plan' => 'Host plan',
        'safety' => 'Safety',
        'technical' => 'Technical issue',
    ];

    /** Unambiguous characters (no 0/O, 1/I/L). */
    private const REFERENCE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public const REFERENCE_PATTERN = 'SR-[2-9A-HJKMNP-Z]{8}';

    protected $fillable = ['user_id', 'subject', 'topic', 'status', 'last_message_at'];

    protected static function booted(): void
    {
        self::creating(function (SupportConversation $request): void {
            $request->reference ??= self::newReference();
        });
    }

    /** A random, unused reference. */
    public static function newReference(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = '';
            for ($index = 0; $index < 8; $index++) {
                $code .= self::REFERENCE_ALPHABET[random_int(0, strlen(self::REFERENCE_ALPHABET) - 1)];
            }
            $reference = 'SR-'.$code;
            if (! self::query()->where('reference', $reference)->exists()) {
                return $reference;
            }
        }

        throw new RuntimeException('Could not create a unique contact request reference.');
    }

    public static function topicLabel(?string $topic): ?string
    {
        return $topic === null ? null : (self::TOPICS[$topic] ?? null);
    }

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class);
    }
}
