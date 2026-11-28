<?php

declare(strict_types=1);

namespace App\Support;

use Normalizer;

final class ChatContactDetailsGuard
{
    public const ERROR_MESSAGE = 'For your safety, sharing phone numbers, email addresses, links, or social media handles in chat is not allowed. Keep your conversation here.';

    private const SOCIAL_PLATFORMS = 'whats\s*app|instagram|insta|facebook|snap\s*chat|telegram|discord|signal|wechat|skype|tiktok|viber|kik';

    public static function containsContactDetails(string $message): bool
    {
        $message = self::normalize($message);

        if (self::containsEmail($message) || self::containsLink($message) || self::containsHandle($message)) {
            return true;
        }

        return self::containsPhoneNumber($message) || self::containsSocialContact($message);
    }

    private static function normalize(string $message): string
    {
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($message, Normalizer::FORM_KC);
            if (is_string($normalized)) {
                $message = $normalized;
            }
        }

        $message = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}]/u', '', $message) ?? $message;

        return strtolower($message);
    }

    private static function containsEmail(string $message): bool
    {
        return preg_match('~(?<![\p{L}\p{N}._%+-])[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.[\p{L}]{2,}~iu', $message) === 1;
    }

    private static function containsLink(string $message): bool
    {
        return preg_match('~(?:\b(?:https?://|ftp://|www\.)[^\s<>()]+|(?<![@\p{L}\p{N}_-])(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}(?:\:\d{1,5})?(?:/[^\s<>()]*)?|\b[a-z0-9_-]{2,}\s+(?:dot|period)\s*[a-z]{2,24}\b)~iu', $message) === 1;
    }

    private static function containsHandle(string $message): bool
    {
        return preg_match('/(?<![\p{L}\p{N}._%+-])@[\p{L}\p{N}._-]{2,}/u', $message) === 1;
    }

    private static function containsSocialContact(string $message): bool
    {
        $platform = self::SOCIAL_PLATFORMS;
        $contactCue = '(?:me|my|number|no\.?|id|username|handle|account|contact|call|text|message|dm|add|follow|find|reach|on|at|go|move|switch|continue|chat|talk|connect|join|share|send)';

        return preg_match('~\b(?:'.$platform.')\b.{0,32}\b'.$contactCue.'\b|\b'.$contactCue.'\b.{0,32}\b(?:'.$platform.')\b|\b(?:'.$platform.')\b\s*[:=]\s*[\p{L}\p{N}._-]{3,}~iu', $message) === 1;
    }

    private static function containsPhoneNumber(string $message): bool
    {
        if (preg_match('/(?<!\p{N})\+?\p{N}{10,15}(?!\p{N})/u', $message) === 1) {
            return true;
        }

        preg_match_all('/(?<!\p{N})\+?\p{N}[\p{N}\s().,\/-]{5,}\p{N}(?!\p{N})/u', $message, $matches);
        foreach ($matches[0] as $match) {
            $digitCount = preg_match_all('/\p{N}/u', $match);
            if ($digitCount >= 7 && $digitCount <= 15 && ! self::isDate($match)) {
                return true;
            }
        }

        return self::containsSpelledOutPhone($message);
    }

    private static function isDate(string $value): bool
    {
        $value = trim($value);

        return preg_match('/^\d{4}[-\/.]\d{1,2}[-\/.]\d{1,2}$/', $value) === 1
            || preg_match('/^\d{1,2}[-\/.]\d{1,2}[-\/.]\d{4}$/', $value) === 1;
    }

    private static function containsSpelledOutPhone(string $message): bool
    {
        $digitToken = '(?:zero|oh|one|two|three|four|five|six|seven|eight|nine|\p{N})';

        return preg_match('~\b'.$digitToken.'(?:[\s,.-]+'.$digitToken.'){6,}\b~iu', $message) === 1;
    }
}
