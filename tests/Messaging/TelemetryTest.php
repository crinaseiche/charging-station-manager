<?php

declare(strict_types=1);

namespace App\Tests\Messaging;

use App\Message\Telemetry\MeterReadingReported;
use App\MessageHandler\StoreMeterReadingHandler;
use App\Messaging\EventId;
use App\Telemetry\DynamoDb\DynamoMeterReadingStore;
use App\Telemetry\DynamoDb\TelemetryReadings;
use App\Telemetry\DynamoDb\TelemetryTable;
use App\Tests\Support\CleansDatabase;
use App\Tests\Support\ResetsDynamoDb;
use AsyncAws\DynamoDb\DynamoDbClient;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Telemetry (Task 018 B, Task 022) without a broker: the store, the Messenger handler and the publisher command.
 * Readings live only in DynamoDB since Task 022, so this needs DynamoDB Local.
 */
#[Group('dynamodb')]
final class TelemetryTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CleansDatabase;
    use ResetsDynamoDb;

    private Connection $connection;

    protected function setUp(): void
    {
        // Reads hide readings older than the TTL (30 days), so the clock is pinned to the test data's day.
        self::mockTime('2026-12-14 12:00:00 UTC');
        self::bootKernel();
        $this->resetTelemetryTable();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->cleanDatabase($this->connection);
    }

    private function reading(): MeterReadingReported
    {
        return new MeterReadingReported(EventId::generate(), 7, 123_456, '2026-12-14T10:00:00+01:00');
    }

    /** @return list<array{readingId: string, meterWh: int, measuredAt: string}> */
    private function storedReadings(int $stationId = 7): array
    {
        $readings = self::getContainer()->get(TelemetryReadings::class);

        return $readings->page($stationId, new \DateTimeImmutable('2026-12-01T00:00:00Z'), new \DateTimeImmutable('2026-12-15T00:00:00Z'), 100)->items;
    }

    public function testTheStoreKeepsEachReadingOnce(): void
    {
        $store = self::getContainer()->get(DynamoMeterReadingStore::class);
        $reading = $this->reading();

        self::assertTrue($store->store($reading, 'native'));
        self::assertFalse($store->store($reading, 'native'), 'A redelivered reading is recognised.');

        self::assertSame([['readingId' => $reading->readingId, 'meterWh' => 123_456, 'measuredAt' => '2026-12-14T09:00:00Z']], $this->storedReadings());
    }

    public function testTheSkipSwitchAcknowledgesWithoutStoring(): void
    {
        $container = self::getContainer();
        $store = new DynamoMeterReadingStore($container->get(DynamoDbClient::class), $container->get(TelemetryTable::class), new Clock(), true);

        self::assertTrue($store->store($this->reading(), 'native'));
        self::assertSame([], $this->storedReadings());
    }

    public function testAnInvalidReadingIsUnrecoverableAndNotStored(): void
    {
        $handler = self::getContainer()->get(StoreMeterReadingHandler::class);

        $valid = EventId::generate();
        $cases = [[$valid, 0, 1, '2026-12-14T10:00:00+00:00'], [$valid, 7, -1, '2026-12-14T10:00:00+00:00'], [$valid, 7, 1, 'yesterday'],
            // the reading id: letters, digits and '-' only, at most 36 characters (a UUID)
            ['not an id!', 7, 1, '2026-12-14T10:00:00+00:00'], [str_repeat('a', 37), 7, 1, '2026-12-14T10:00:00+00:00']];
        foreach ($cases as [$id, $station, $wh, $at]) {
            try {
                $handler(new MeterReadingReported($id, $station, $wh, $at));
                self::fail('An invalid reading must not be accepted.');
            } catch (UnrecoverableMessageHandlingException) {
            }
        }
        self::assertSame([], $this->storedReadings());
    }

    public function testTheMessengerHandlerStoresWhatTheTelemetryTransportDelivers(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $reading = $this->reading();

        $bus->dispatch($reading, [new ReceivedStamp('telemetry')]);
        $bus->dispatch($reading, [new ReceivedStamp('telemetry')]);

        self::assertCount(1, $this->storedReadings());
    }

    public function testThePublisherSendsEveryReadingToTheTelemetryTransportOnly(): void
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('app:telemetry:publish'));

        self::assertSame(Command::SUCCESS, $tester->execute(['--count' => '25', '--stations' => '5']));

        $telemetry = self::getContainer()->get('messenger.transport.telemetry');
        self::assertInstanceOf(InMemoryTransport::class, $telemetry);
        self::assertCount(25, $telemetry->getSent());
        self::assertStringContainsString('25 published (confirmed), 0 rejected', $tester->getDisplay());
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'outbox'"), 'Telemetry never goes through the outbox.');
    }

    public function testCommandsRejectInvalidOptions(): void
    {
        $application = new Application(self::$kernel ?? self::bootKernel());

        self::assertSame(Command::INVALID, (new CommandTester($application->find('app:telemetry:publish')))->execute(['--count' => '0']));
        self::assertSame(Command::INVALID, (new CommandTester($application->find('app:telemetry:consume-native')))->execute(['--prefetch' => '0']));
        self::assertSame(Command::INVALID, (new CommandTester($application->find('app:telemetry:consume-native')))->execute(['--queue' => 'bad name']));
    }
}
