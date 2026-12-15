<?php

declare(strict_types=1);

namespace App\Tests\Messaging;

use App\Message\Telemetry\MeterReadingReported;
use App\Messaging\EventId;
use App\Telemetry\DynamoDb\TelemetryReadings;
use App\Tests\Support\CleansDatabase;
use App\Tests\Support\ResetsDynamoDb;
use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Telemetry against a REAL RabbitMQ (Task 018, increment B), on throwaway queues (test.<random>.*), deleted afterwards:
 * - backpressure: a full queue with "reject-publish" makes the confirmed publish fail (nack → TransportException);
 * - the native consumer (basic.consume + prefetch) decodes and stores what Messenger published, then stops when idle.
 * Skipped without a broker, unless REQUIRE_AMQP_TESTS=1 (CI).
 */
#[Group('amqp')]
final class TelemetryBrokerTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CleansDatabase;
    use ResetsDynamoDb;

    /** @var list<Connection> */
    private array $connections = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('amqp')) {
            self::markTestSkipped('ext-amqp is not installed.');
        }
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            try {
                foreach ($connection->getQueueNames() as $queue) {
                    $connection->queue($queue)->delete();
                }
                $connection->exchange()->delete();
            } catch (\AMQPException) {
                // best effort cleanup
            }
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $queueArguments */
    private function connection(string $queue, array $queueArguments): Connection
    {
        $env = static fn (string $name, string $default): string => \is_string(getenv($name)) && '' !== getenv($name) ? (string) getenv($name) : $default;
        $dsn = sprintf('amqp://%s:%s@%s:%s/%%2f', rawurlencode($env('RABBITMQ_USER', 'app')), rawurlencode($env('RABBITMQ_PASSWORD', 'CHANGE_ME')), $env('RABBITMQ_HOST', 'rabbitmq'), $env('RABBITMQ_PORT', '5672'));
        $connection = Connection::fromDsn($dsn, [
            'exchange' => ['name' => $queue.'.x', 'type' => 'direct', 'default_publish_routing_key' => 'meter.reading'],
            'queues' => [$queue => ['binding_keys' => ['meter.reading'], 'arguments' => $queueArguments]],
            'confirm_timeout' => 5,
        ]);
        try {
            $connection->setup();
        } catch (\AMQPException $e) {
            if ('1' === getenv('REQUIRE_AMQP_TESTS')) {
                throw $e;
            }
            self::markTestSkipped('No RabbitMQ reachable: '.$e->getMessage());
        }
        $this->connections[] = $connection;

        return $connection;
    }

    private function publish(Connection $connection, MeterReadingReported $reading): void
    {
        $serializer = self::getContainer()->get('messenger.transport.symfony_serializer');
        self::assertInstanceOf(SerializerInterface::class, $serializer);
        $encoded = $serializer->encode(new Envelope($reading));
        $connection->publish($encoded['body'], $encoded['headers'] ?? [], 0, new AmqpStamp('meter.reading'));
    }

    private function reading(): MeterReadingReported
    {
        return new MeterReadingReported(EventId::generate(), 3, 1_000, '2026-12-14T10:00:00+00:00');
    }

    public function testAFullQueueRejectsThePublishAndTheProducerSeesIt(): void
    {
        $queue = 'test.'.bin2hex(random_bytes(4)).'.full';
        $connection = $this->connection($queue, ['x-queue-type' => 'quorum', 'x-max-length' => 2, 'x-overflow' => 'reject-publish']);

        $accepted = 0;
        $rejection = null;
        for ($i = 0; $i < 10 && null === $rejection; ++$i) {
            try {
                $this->publish($connection, $this->reading());
                ++$accepted;
            } catch (TransportException $e) {
                $rejection = $e;
            }
        }

        self::assertNotNull($rejection, 'A full queue must refuse further publishes.');
        // Observed on RabbitMQ 4.4: a QUORUM queue refuses only once it is already OVER the limit, so one message
        // past x-max-length gets in (limit 2: the 3rd is accepted, the 4th rejected).
        self::assertSame(3, $accepted);
        self::assertStringContainsString('negative acknowledgment', $rejection->getMessage());
    }

    #[Group('dynamodb')]
    public function testTheNativeConsumerStoresWhatMessengerPublished(): void
    {
        // Readings are stored in DynamoDB (Task 022); reads hide readings past the TTL, so the clock is pinned.
        self::mockTime('2026-12-14 12:00:00 UTC');
        $this->resetTelemetryTable();
        $this->cleanDatabase(self::getContainer()->get(DbalConnection::class));
        $queue = 'test.'.bin2hex(random_bytes(4)).'.native';
        $connection = $this->connection($queue, ['x-queue-type' => 'quorum']);
        for ($i = 0; $i < 5; ++$i) {
            $this->publish($connection, $this->reading());
        }

        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('app:telemetry:consume-native'));
        self::assertSame(Command::SUCCESS, $tester->execute(['--queue' => $queue, '--prefetch' => '3', '--idle' => '1']));

        self::assertStringContainsString('5 stored, 0 rejected, with prefetch 3', $tester->getDisplay());
        $stored = self::getContainer()->get(TelemetryReadings::class)->page(3, new \DateTimeImmutable('2026-12-14T00:00:00Z'), new \DateTimeImmutable('2026-12-15T00:00:00Z'), 100);
        self::assertCount(5, $stored->items);
        self::assertSame(0, $connection->countMessagesInQueues(), 'Every message was acknowledged.');
    }

    public function testTheNativeConsumerRejectsAMalformedMessageAndKeepsGoing(): void
    {
        $this->cleanDatabase(self::getContainer()->get(DbalConnection::class));
        $queue = 'test.'.bin2hex(random_bytes(4)).'.malformed';
        $connection = $this->connection($queue, ['x-queue-type' => 'quorum']);
        $connection->publish('{"not": "a reading"}', ['type' => MeterReadingReported::class, 'Content-Type' => 'application/json'], 0, new AmqpStamp('meter.reading'));
        $this->publish($connection, $this->reading());

        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('app:telemetry:consume-native'));
        self::assertSame(Command::FAILURE, $tester->execute(['--queue' => $queue, '--prefetch' => '10', '--idle' => '1']));

        self::assertStringContainsString('1 stored, 1 rejected', $tester->getDisplay());
        self::assertSame(0, $connection->countMessagesInQueues(), 'The malformed message was rejected, not requeued.');
    }

    public function testTheNativeConsumerFailsOnAMissingQueueInsteadOfReportingIdle(): void
    {
        $this->connection('test.'.bin2hex(random_bytes(4)).'.probe', []); // skips the test without a broker

        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('app:telemetry:consume-native'));
        $started = microtime(true);
        self::assertSame(Command::FAILURE, $tester->execute(['--queue' => 'test.does-not-exist.'.bin2hex(random_bytes(4)), '--idle' => '30']));

        self::assertLessThan(10, microtime(true) - $started, 'It must fail at once, not wait for the idle timeout.');
        self::assertStringContainsString('Consumer failed', $tester->getDisplay());
    }
}
