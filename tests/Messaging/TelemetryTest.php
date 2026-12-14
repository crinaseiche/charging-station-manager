<?php

declare(strict_types=1);

namespace App\Tests\Messaging;

use App\Message\Telemetry\MeterReadingReported;
use App\MessageHandler\StoreMeterReadingHandler;
use App\Messaging\EventId;
use App\Telemetry\MeterReadingStore;
use App\Tests\Support\CleansDatabase;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Telemetry (Task 018, increment B) without a broker: the store, the Messenger handler and the publisher command. */
final class TelemetryTest extends KernelTestCase
{
    use CleansDatabase;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->cleanDatabase($this->connection);
    }

    private function reading(): MeterReadingReported
    {
        return new MeterReadingReported(EventId::generate(), 7, 123_456, '2026-12-14T10:00:00+01:00');
    }

    public function testTheStoreKeepsEachReadingOnce(): void
    {
        $store = self::getContainer()->get(MeterReadingStore::class);
        $reading = $this->reading();

        self::assertTrue($store->store($reading, 'native'));
        self::assertFalse($store->store($reading, 'native'), 'A redelivered reading is recognised.');

        $row = $this->connection->fetchAssociative('SELECT station_id, meter_wh, measured_at, consumer FROM meter_reading');
        self::assertIsArray($row);
        self::assertSame(['station_id' => 7, 'meter_wh' => 123_456, 'measured_at' => '2026-12-14 09:00:00', 'consumer' => 'native'], [
            'station_id' => (int) $row['station_id'], 'meter_wh' => (int) $row['meter_wh'], 'measured_at' => $row['measured_at'], 'consumer' => $row['consumer'],
        ]);
    }

    public function testTheSkipSwitchAcknowledgesWithoutStoring(): void
    {
        $store = new MeterReadingStore($this->connection, new Clock(), true);

        self::assertTrue($store->store($this->reading(), 'native'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM meter_reading'));
    }

    public function testAnInvalidReadingIsUnrecoverableAndNotStored(): void
    {
        $handler = self::getContainer()->get(StoreMeterReadingHandler::class);

        $valid = EventId::generate();
        $cases = [[$valid, 0, 1, '2026-12-14T10:00:00+00:00'], [$valid, 7, -1, '2026-12-14T10:00:00+00:00'], [$valid, 7, 1, 'yesterday'],
            // the reading id: letters, digits and '-' only, at most 36 characters (the MySQL column)
            ['not an id!', 7, 1, '2026-12-14T10:00:00+00:00'], [str_repeat('a', 37), 7, 1, '2026-12-14T10:00:00+00:00']];
        foreach ($cases as [$id, $station, $wh, $at]) {
            try {
                $handler(new MeterReadingReported($id, $station, $wh, $at));
                self::fail('An invalid reading must not be accepted.');
            } catch (UnrecoverableMessageHandlingException) {
            }
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM meter_reading'));
    }

    public function testTheMessengerHandlerStoresWhatTheTelemetryTransportDelivers(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $reading = $this->reading();

        $bus->dispatch($reading, [new ReceivedStamp('telemetry')]);
        $bus->dispatch($reading, [new ReceivedStamp('telemetry')]);

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM meter_reading'));
        self::assertSame(StoreMeterReadingHandler::CONSUMER, $this->connection->fetchOne('SELECT consumer FROM meter_reading'));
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
