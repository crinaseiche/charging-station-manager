<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The RabbitMQ transport "events" (Task 018): credentials must survive the DSN unchanged, the transport declares no
 * queue of its own, and tests never need a broker.
 *
 * Connection::fromDsn() only parses (it connects lazily), so no broker is needed. It has no public getter for the
 * parsed options, so they are read through reflection.
 */
final class AmqpDsnTest extends KernelTestCase
{
    private const string PASSWORD = 'p@ss:w/rd%#?';

    public function testCredentialsWithSpecialCharactersSurviveTheDsn(): void
    {
        $options = $this->privateArray($this->connection(), 'connectionOptions');

        self::assertSame('app', $options['login']);
        self::assertSame(self::PASSWORD, $options['password']);
        self::assertSame('rabbitmq', $options['host']);
        self::assertSame(5672, $options['port']);
        self::assertSame('/', $options['vhost']);
    }

    public function testTheTransportPublishesToTheTopicExchangeAndDeclaresNoQueue(): void
    {
        $connection = $this->connection();
        $exchange = $this->privateArray($connection, 'exchangeOptions');

        self::assertSame('charging.events', $exchange['name']);
        self::assertSame('topic', $exchange['type']);
        // Without "queues: []" Symfony would declare a queue named after the exchange.
        self::assertSame([], $connection->getQueueNames());
    }

    public function testTheEventsTransportIsInMemoryInTests(): void
    {
        self::bootKernel();

        self::assertInstanceOf(InMemoryTransport::class, self::getContainer()->get('messenger.transport.events'));
    }

    /**
     * The DSN and options exactly as config/packages/messenger.yaml builds them: %env(urlencode:...)% is rawurlencode().
     */
    private function connection(): Connection
    {
        $dsn = 'amqp://'.rawurlencode('app').':'.rawurlencode(self::PASSWORD).'@rabbitmq:5672/%2f/charging.events';

        return Connection::fromDsn($dsn, [
            'exchange' => ['name' => 'charging.events', 'type' => 'topic'],
            'queues' => [],
        ]);
    }

    /**
     * @return array<mixed>
     */
    private function privateArray(Connection $connection, string $property): array
    {
        $value = (new \ReflectionProperty(Connection::class, $property))->getValue($connection);
        self::assertIsArray($value);

        return $value;
    }
}
