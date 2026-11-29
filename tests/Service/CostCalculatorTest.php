<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ChargingSession;
use App\Service\CostCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CostCalculatorTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function costs(): iterable
    {
        yield 'zero energy' => [0, 35, 0];
        yield 'exactly one kWh' => [1000, 35, 35];
        yield '25.5 kWh' => [25_500, 35, 893]; // 892.5 cents, rounded half up
        yield 'just below half a cent' => [14, 35, 0]; // 0.49
        yield 'exactly half a cent' => [10, 50, 1]; // 0.5
        yield 'free tariff' => [10_000, 0, 0];
        yield 'maximum energy and price' => [ChargingSession::MAX_ENERGY_WH, ChargingSession::MAX_PRICE_CENTS_PER_KWH, 10_000_000];
    }

    #[DataProvider('costs')]
    public function testCostIsComputedInIntegerCentsRoundedHalfUp(int $energyWh, int $price, int $expected): void
    {
        self::assertSame($expected, (new CostCalculator())->costCents($energyWh, $price));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function outOfRange(): iterable
    {
        yield 'negative energy' => [-1, 35];
        yield 'too much energy' => [ChargingSession::MAX_ENERGY_WH + 1, 35];
        yield 'negative price' => [1000, -1];
        yield 'price too high' => [1000, ChargingSession::MAX_PRICE_CENTS_PER_KWH + 1];
    }

    #[DataProvider('outOfRange')]
    public function testInputsThatCouldOverflowAreRejected(int $energyWh, int $price): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new CostCalculator())->costCents($energyWh, $price);
    }
}
