<?php

declare(strict_types=1);

namespace App\Tests\Telemetry;

use App\Message\Telemetry\MeterReadingReported;
use App\Messaging\EventId;
use App\Telemetry\ConfiguredMeterReadingSink;
use App\Telemetry\DynamoDb\DynamoMeterReadingStore;
use App\Telemetry\MeterReadingSink;
use App\Telemetry\MeterReadingStore;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** TELEMETRY_SINK selection (Task 020). Needs no DynamoDB: nothing here writes. */
final class ConfiguredMeterReadingSinkTest extends KernelTestCase
{
    public function testTheConfiguredSinkUsesMySqlByDefault(): void
    {
        self::bootKernel();
        $sink = self::getContainer()->get(MeterReadingSink::class);

        self::assertInstanceOf(ConfiguredMeterReadingSink::class, $sink);
        self::assertSame('mysql', $sink->name());
    }

    public function testAnUnknownSinkIsAConfigurationErrorNotAnInvalidReading(): void
    {
        self::bootKernel();
        $sink = new ConfiguredMeterReadingSink(
            self::getContainer()->get(MeterReadingStore::class),
            self::getContainer()->get(DynamoMeterReadingStore::class),
            'redis',
        );

        $this->expectException(\LogicException::class);
        $sink->store(new MeterReadingReported(EventId::generate(), 7, 1, '2026-12-14T10:00:00+00:00'), 'native');
    }
}
