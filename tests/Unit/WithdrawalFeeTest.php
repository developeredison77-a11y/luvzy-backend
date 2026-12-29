<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Wallet\WithdrawalFee;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WithdrawalFeeTest extends TestCase
{
    public function test_five_percent_of_the_gross_is_deducted(): void
    {
        $this->assertSame(['gross' => 436_323, 'bps' => 500, 'fee' => 21_816, 'handling' => 0, 'net' => 414_507], WithdrawalFee::quote(436_323, 500, 0));
    }

    public function test_the_fee_rounds_half_up_to_the_paisa(): void
    {
        $this->assertSame(1, WithdrawalFee::quote(10, 500, 0)['fee']);
        $this->assertSame(0, WithdrawalFee::quote(9, 500, 0)['fee']);
        $this->assertSame(2, WithdrawalFee::quote(30, 500, 0)['fee']);
        $this->assertSame(1, WithdrawalFee::quote(29, 500, 0)['fee']);
    }

    public function test_zero_and_full_rates_and_the_handling_charge(): void
    {
        $this->assertSame(1000, WithdrawalFee::quote(1000, 0, 0)['net']);
        $this->assertSame(0, WithdrawalFee::quote(1000, 10_000, 0)['net']);
        $this->assertSame(900, WithdrawalFee::quote(1000, 500, 50)['net']);
    }

    /** @return array<string, array{int, int, int}> */
    public static function invalidInputs(): array
    {
        return [
            'negative rate' => [1000, -1, 0],
            'rate above 100 percent' => [1000, 10_001, 0],
            'negative gross' => [-1, 500, 0],
            'negative handling' => [1000, 500, -1],
            'net below zero' => [1000, 500, 951],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_refused(int $gross, int $bps, int $handling): void
    {
        $this->expectException(InvalidArgumentException::class);

        WithdrawalFee::quote($gross, $bps, $handling);
    }
}
