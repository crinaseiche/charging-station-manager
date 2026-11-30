<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\StationOccupancy;
use App\Enum\StationStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StationOccupancyTest extends TestCase
{
    /**
     * @return iterable<string, array{StationStatus, bool, StationOccupancy}>
     */
    public static function combinations(): iterable
    {
        yield 'active, idle' => [StationStatus::Active, false, StationOccupancy::Available];
        yield 'active, charging' => [StationStatus::Active, true, StationOccupancy::Charging];
        yield 'inactive, idle' => [StationStatus::Inactive, false, StationOccupancy::Unavailable];
        yield 'inactive, charging' => [StationStatus::Inactive, true, StationOccupancy::Charging];
        yield 'maintenance, idle' => [StationStatus::Maintenance, false, StationOccupancy::Unavailable];
        yield 'maintenance, charging' => [StationStatus::Maintenance, true, StationOccupancy::Charging];
    }

    #[DataProvider('combinations')]
    public function testItIsDerivedFromTheStatusAndTheActiveSession(StationStatus $status, bool $hasActiveSession, StationOccupancy $expected): void
    {
        self::assertSame($expected, StationOccupancy::resolve($status, $hasActiveSession));
    }
}
