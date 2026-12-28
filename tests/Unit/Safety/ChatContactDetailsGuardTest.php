<?php

declare(strict_types=1);

namespace Tests\Unit\Safety;

use App\Support\ChatContactDetailsGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChatContactDetailsGuardTest extends TestCase
{
    #[DataProvider('shared')]
    public function test_flags_contact_details(string $text): void
    {
        self::assertTrue(ChatContactDetailsGuard::containsContactDetails($text));
    }

    /** @return list<array{string}> */
    public static function shared(): array
    {
        return array_map(static fn (string $text): array => [$text], [
            '9_8_7_6_5_4_3_2_1_0',
            '9*8*7*6*5*4*3*2*1*0',
            '9|8|7|6|5|4|3|2|1|0',
            '9 8 7 6 5 # 4 3 2 1 0',
            '9eight7six5four3two1zero',
            'nine8seven6five4three2one0',
            'nineeightsevensixfivefourthreetwoonezero',
            'nine/eight/seven/six/five/four/three/two/one/zero',
            'nine_eight_seven_six_five_four_three_two_one_zero',
            'नौ आठ सात छह पांच चार तीन दो एक शून्य',
            '९८७६५४३२१०',
            '98765 and then 43210',
            '98765 43210',
            '+91 98765 43210',
            '98o76 5432l0',
            "9\u{FE0F}\u{20E3}8\u{FE0F}\u{20E3}7\u{FE0F}\u{20E3}6\u{FE0F}\u{20E3}5\u{FE0F}\u{20E3}4\u{FE0F}\u{20E3}3\u{FE0F}\u{20E3}2\u{FE0F}\u{20E3}1\u{FE0F}\u{20E3}0\u{FE0F}\u{20E3}",
            'ek do teen char paanch chhe saat aath nau shunya',
            'nau aath saat chhe paanch char teen do ek shunya',
            // Spelled-out numbers with only one or two different digits (flagged before Pre-Batch 3, must stay flagged).
            'my number is nine nine nine nine eight eight eight eight eight eight',
            'nine nine nine nine eight eight eight eight eight eight',
            'seven seven seven seven seven six six six six six',
            'my number 6  nine  9  9  nine  nine  nine  nine',
            'nau nau nau nau nau aath aath aath aath aath',
            '98765-43210 lol',
            '9876543210o',
            'call9876543210now',
            '9999999999',
            '9876543210 9876543211',
            'someone@example.com',
            'see www.example.com',
            'ping @some_handle',
            'add me on instagram',
            '_a.evil.com',
            'visit _x.badsite.com/path',
            '-a.evil.com',
            '_1.onlyfans.com',
            '9 12:34 56789',
            '98 12:30 45678',
            '9876 2001.02.03 543',
            'my phone: 2009-08-07 6543',
            '९८७६५ and then ४३२१०',
            '٩٨٧٦٥ and ٤٣٢١٠',
            'one 1 2 3 4 5 6',
            'my number 987 then 654 then 3210',
            'whatsapp 98765 baaki wala 43210',
        ]);
    }

    #[DataProvider('ordinary')]
    public function test_allows_ordinary_text(string $text): void
    {
        self::assertFalse(ChatContactDetailsGuard::containsContactDetails($text));
    }

    /** @return list<array{string}> */
    public static function ordinary(): array
    {
        return array_map(static fn (string $text): array => [$text], [
            'do do do do do do do',
            'oh oh oh oh oh oh oh',
            'one two three four five, here we go',
            'I have two sisters and one brother, we are three kids and five cousins',
            'I was born in 1990 and live at flat 12',
            'see you at 10 lol',
            '2oo2 batch room 101',
            'my pin is 1l0o1 ok',
            '₹500 for 30 minutes',
            '10:30 on 12/05/2026',
            '12/05/2026 10:30',
            'sixteen seventeen nineteen fourteen',
            'salary went from 25000 to 30000',
            'I am 25, moved here in 2019',
            '10 lol 20 times',
            'do you like chai? ek baar try karo',
            "Let's do 10 20 30",
            'oh 500 600 coins',
            'packs are 799 and 999 and 1299',
            'packs are 799, 999 and 1299',
        ]);
    }
}
