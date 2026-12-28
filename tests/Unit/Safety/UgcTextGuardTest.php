<?php

declare(strict_types=1);

namespace Tests\Unit\Safety;

use App\Support\UgcTextGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UgcTextGuardTest extends TestCase
{
    #[DataProvider('blocked')]
    public function test_blocks(string $text, string $key): void
    {
        self::assertSame($key, UgcTextGuard::violation($text));
    }

    public static function blocked(): array
    {
        $solicitation = UgcTextGuard::SOLICITATION;

        return [
            'phone' => ['Call me on 9876543210', UgcTextGuard::CONTACT_DETAILS],
            'paid meet' => ['Paid meet available', $solicitation],
            'paid meeting' => ['open to paid-meetings', $solicitation],
            'paid meetup' => ['PAID MEET UP', $solicitation],
            'escort' => ['I am an escort', $solicitation],
            'escort service' => ['escort service here', $solicitation],
            'zero width' => ["es\u{200B}cort service", $solicitation],
            'outcall' => ['outcall only', $solicitation],
            'incall' => ['In-call available', $solicitation],
            'price per night' => ['5000 per night', $solicitation],
            'rate per night' => ['my rate is good per night', $solicitation],
            'rupees per night' => ['₹ 800 / night', $solicitation],
            'hourly meeting' => ['ask my hourly rate for meeting', $solicitation],
        ];
    }

    #[DataProvider('allowed')]
    public function test_allows_ordinary_text(string $text): void
    {
        self::assertNull(UgcTextGuard::violation($text));
    }

    public static function allowed(): array
    {
        return [
            ['I love meeting new people'],
            ['I work the night shift'],
            ['I sleep 8 hours per night'],
            ['Will you escort my sister home'],
            ['I was in call with mom'],
            ['Incoming calls are welcome'],
            ['I paid for the meal before we meet online'],
            ['Characters per night in my novel'],
            [''],
        ];
    }
}
