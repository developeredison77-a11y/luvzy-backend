<?php

declare(strict_types=1);

namespace App\Support;

use Normalizer;

/**
 * Checks text a member writes for others to see: contact details (ChatContactDetailsGuard) and a short list of
 * phrases that offer paid offline meetings. The list is deliberately narrow; reports cover the rest.
 */
final class UgcTextGuard
{
    public const CONTACT_DETAILS = 'ugc.contact_details';

    public const SOLICITATION = 'ugc.solicitation';

    /**
     * Dotted degree names ("B.Tech", "M.Sc") read as web addresses. Only these, standing alone: a longer host, a path or
     * an address around them is still checked.
     */
    private const DEGREE_ABBREVIATION = '~(?<![\p{L}\p{N}.@/_-])(?:(?:b|m)\.(?:tech|sc|com|a|e|ed|ca|ba|arch|des|pharm|phil|d)|ph\.d|ll\.(?:b|m)|d\.ed|m\.b\.b\.s|b\.d\.s)(?![\p{L}\p{N}/@:_-]|\.[\p{L}\p{N}])~iu';

    private const SOLICITATION_PATTERNS = [
        '~\bpaid[\s-]+meet(?:ing)?s?(?:[\s-]*ups?)?\b~u',
        // "escort my sister home" is ordinary English, so "escort" followed by a person or object is allowed.
        '~\bescorts?\b(?!\s+(?:me|you|him|her|them|us|my|your|his|their|our|the)\b)~u',
        '~\b(?:in|out)-?calls?\b~u',
        // "per night" alone is ordinary ("8 hours per night"); it needs a price next to it.
        '~(?:(?:₹|\$|\b(?:rs\.?|inr|rates?|charges?|price)(?![a-z]))[^.!?]{0,24}|\b(?:\d{3,}|\d+k)\s*(?:rupees\s*)?)(?:\bper\s+night\b|/\s*night\b)~u',
        '~\b(?:hourly\s+rates?|rates?\s+per\s+hour)\s+(?:for|to)\s+meet(?:ing|up)?s?\b~u',
    ];

    /** The translation key of the first rule the text breaks, or null when it is fine. */
    public static function violation(string $text): ?string
    {
        $withoutDegrees = preg_replace_callback(self::DEGREE_ABBREVIATION, static fn (array $degree): string => str_replace('.', '', $degree[0]), $text) ?? $text;
        if (ChatContactDetailsGuard::containsContactDetails($withoutDegrees)) {
            return self::CONTACT_DETAILS;
        }

        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($text, Normalizer::FORM_KC);
            $text = is_string($normalized) ? $normalized : $text;
        }
        $text = mb_strtolower(preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}]/u', '', $text) ?? $text);

        foreach (self::SOLICITATION_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return self::SOLICITATION;
            }
        }

        return null;
    }
}
