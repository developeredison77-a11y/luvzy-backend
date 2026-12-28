<?php

declare(strict_types=1);

namespace App\Support;

use IntlChar;
use Normalizer;

final class ChatContactDetailsGuard
{
    public const ERROR_MESSAGE = 'For your safety, sharing phone numbers, email addresses, links, or social media handles in chat is not allowed. Keep your conversation here.';

    /**
     * English, romanised Hindi and Devanagari digit words. Longest spelling first where one starts another; "sixteen"
     * and the like are numbers, not "six" glued to "teen" (3).
     */
    private const DIGIT_WORDS = [
        'zero' => '0', 'oh' => '0', 'one' => '1', 'two' => '2', 'three' => '3', 'four(?!teen)' => '4', 'five' => '5',
        'six(?!teen)' => '6', 'seven(?!teen)' => '7', 'eight' => '8', 'nine(?!teen)' => '9',
        'shunya' => '0', 'ek' => '1', 'do' => '2', 'teen' => '3', 'tin' => '3', 'chaar' => '4', 'char' => '4',
        'paanch' => '5', 'panch' => '5', 'chhah' => '6', 'chhe' => '6', 'che' => '6', 'saat' => '7', 'sat' => '7',
        'aath' => '8', 'ath' => '8', 'nau' => '9',
        'शून्य' => '0', 'एक' => '1', 'दो' => '2', 'तीन' => '3', 'चार' => '4', 'पांच' => '5', 'पाँच' => '5',
        'छह' => '6', 'छः' => '6', 'छे' => '6', 'सात' => '7', 'आठ' => '8', 'नौ' => '9',
    ];

    /** Full dates and clock times are not parts of a phone number. */
    private const DATE_OR_TIME = '~(?<![\p{N}:])(?:(?:19|20)\d\d([-/.])(?:0?[1-9]|1[0-2])\1(?:0?[1-9]|[12]\d|3[01])|(?:0?[1-9]|[12]\d|3[01])([-/.])(?:0?[1-9]|1[0-2])\2(?:19|20)\d\d|(?:[01]?\d|2[0-3]):[0-5]\d)(?![\p{N}:])~u';

    /** Words that may join the two halves of a split mobile number; any other word means two separate numbers. */
    private const NUMBER_CONNECTORS = 'and|then|n|aur|phir|fir|is|are|rest|next|last|after|that|the|followed|by|plus|और|फिर';

    /** With one of these in the message, numbers split by any few words are added up. */
    private const PHONE_CUE = '~\b(?:number|numbr|nambar|num|phone|mobile|contact|whats\s*app|call\s+me|reach\s+me)\b|\bno\.|नंबर|फोन~u';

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

        // Invisible characters, and the variation selector and keycap mark of emoji digits ("9️⃣" reads as "9").
        $message = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}\x{FE0F}\x{20E3}]/u', '', $message) ?? $message;
        $message = strtolower($message);

        // Decimal digits of other scripts ("९८७६५", "٤٣٢١٠") become ASCII, so every number rule reads them.
        if (class_exists(IntlChar::class)) {
            $message = preg_replace_callback('/(?![0-9])\p{Nd}/u', static fn (array $digit): string => (string) IntlChar::charDigitValue($digit[0]), $message) ?? $message;
        }

        // A letter O or l/i written inside a word made of digits stands for 0 or 1 ("98o76 5432l0"); only inside such a
        // word, so ordinary words next to numbers ("10 lol") are left alone.
        return preg_replace_callback('/(?<![\p{L}\p{N}])[\p{N}oli]++(?![\p{L}\p{N}])/u', static fn (array $word): string => preg_match_all('/\p{N}/u', $word[0]) >= 2 ? strtr($word[0], ['o' => '0', 'l' => '1', 'i' => '1']) : $word[0], $message) ?? $message;
    }

    private static function containsEmail(string $message): bool
    {
        return preg_match('~(?<![\p{L}\p{N}._%+-])[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.[\p{L}]{2,}~iu', $message) === 1;
    }

    private static function containsLink(string $message): bool
    {
        return preg_match('~(?:\b(?:https?://|ftp://|www\.)[^\s<>()]+|(?<![@\p{L}\p{N}_-])[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.[a-z]{2}|(?<![a-z0-9_-])[a-z0-9_-]{2,}+\s+(?:dot|period)\s*[a-z]{2,24}\b)~iu', $message) === 1;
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

    /**
     * A run is the digits (numerals or digit words) with no other word between them; punctuation, symbols and emoji do
     * not break it. Seven numerals make a phone number. So do seven digits of three or more different values when
     * numbers of two digits or more do not outnumber the digit words ("do 10 20 30" is not a number). A run made only of
     * dates and clock times is ignored; with any other digit in it, everything counts.
     */
    private static function containsPhoneNumber(string $message): bool
    {
        preg_match_all('/\p{N}+|\p{L}[\p{L}\p{M}]*+/u', $message, $tokens, PREG_OFFSET_CAPTURE);

        $runs = [];
        $run = null;
        foreach ($tokens[0] as [$token, $offset]) {
            $isNumeral = preg_match('/^\p{N}/u', $token) === 1;
            $digits = $isNumeral ? $token : self::wordDigits($token);
            if ($digits === null) {
                if ($run !== null) {
                    $runs[] = $run;
                    $run = null;
                }

                continue;
            }

            $run ??= ['digits' => '', 'numerals' => 0, 'words' => 0, 'numbers' => 0, 'start' => $offset, 'end' => $offset];
            $run['digits'] .= $digits;
            if ($isNumeral) {
                $length = mb_strlen($token);
                $run['numerals'] += $length;
                $run['numbers'] += $length > 1 ? 1 : 0;
            } else {
                $run['words'] += strlen($digits);
            }
            $run['end'] = $offset + strlen($token);
        }
        if ($run !== null) {
            $runs[] = $run;
        }

        $hasCue = preg_match(self::PHONE_CUE, $message) === 1;
        foreach ($runs as $index => $run) {
            if (self::isOnlyDatesAndTimes(substr($message, $run['start'], $run['end'] - $run['start']))) {
                $runs[$index]['digits'] = '';

                continue;
            }

            // A spelled-out run needs variety ("do do do ..." is ordinary text) unless it reads as a mobile number or
            // follows a phone cue ("my number is nine nine nine nine eight eight ...").
            if ($run['numerals'] >= 7 || ($run['numbers'] <= $run['words'] && mb_strlen($run['digits']) >= 7
                && (count(array_unique(mb_str_split($run['digits']))) >= 3 || $hasCue || preg_match('/^(?:0|91)?[6-9]\d{9}$/', $run['digits']) === 1))) {
                return true;
            }
        }

        return self::containsSplitMobileNumber($message, $runs);
    }

    private static function isOnlyDatesAndTimes(string $value): bool
    {
        $rest = preg_replace(self::DATE_OR_TIME, ' ', $value, -1, $count) ?? $value;

        return $count > 0 && preg_match('/[\p{L}\p{N}]/u', $rest) !== 1;
    }

    /** The digits a word stands for, also when several digit words are glued ("nineeight"); null for any other word. */
    private static function wordDigits(string $word): ?string
    {
        static $pattern = null, $values = [];
        if ($pattern === null) {
            $pattern = implode('|', array_keys(self::DIGIT_WORDS));
            $values = array_combine(str_replace('(?!teen)', '', array_keys(self::DIGIT_WORDS)), self::DIGIT_WORDS);
        }

        if (preg_match('/^(?>'.$pattern.')++$/u', $word) !== 1) {
            return null;
        }

        preg_match_all('/'.$pattern.'/u', $word, $parts);

        return implode('', array_map(static fn (string $part): string => (string) $values[$part], $parts[0]));
    }

    /**
     * A mobile number split by words ("98765 and then 43210"). Only an exact Indian mobile number counts (10 digits from
     * 6-9, or with 91 in front) built from parts of three digits or more. Without a phone cue it must be exactly two
     * parts joined by connector words, neither of them a comma list, so price lists ("799 and 999 and 1299") are not
     * added up.
     *
     * @param  list<array{digits: string, start: int, end: int}>  $runs
     */
    private static function containsSplitMobileNumber(string $message, array $runs): bool
    {
        $hasCue = preg_match(self::PHONE_CUE, $message) === 1;
        $connectors = '/^[^\p{L}\p{N}]*+(?:(?:'.self::NUMBER_CONNECTORS.')(?![\p{L}\p{M}])[^\p{L}\p{N}]*+){1,4}+$/u';

        $chains = [];
        $chain = [];
        $end = 0;
        foreach ($runs as $run) {
            if (mb_strlen($run['digits']) < 3) {
                $chains[] = $chain;
                $chain = [];

                continue;
            }

            $gap = $run['start'] - $end;
            if ($gap > 24 || (! $hasCue && preg_match($connectors, substr($message, $end, $gap)) !== 1)) {
                $chains[] = $chain;
                $chain = [];
            }
            $chain[] = $run;
            $end = $run['end'];
        }
        $chains[] = $chain;

        foreach ($chains as $chain) {
            if (! $hasCue) {
                if (count($chain) !== 2) {
                    continue;
                }
                foreach ($chain as $part) {
                    if (preg_match('/\p{N}{2}\s*,\s*\p{N}{2}/u', substr($message, $part['start'], $part['end'] - $part['start'])) === 1) {
                        continue 2;
                    }
                }
            }

            $candidates = [];
            foreach ($chain as $part) {
                $digits = $part['digits'];
                $joined = array_map(static fn (string $previous): string => $previous.$digits, $candidates);
                foreach ($joined as $number) {
                    if (preg_match('/^(?:91)?[6-9]\p{N}{9}$/u', $number) === 1) {
                        return true;
                    }
                }

                $candidates = array_values(array_filter([$digits, ...$joined], static fn (string $number): bool => mb_strlen($number) < 12));
            }
        }

        return false;
    }
}
