<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Yaml\Yaml;

/**
 * The RabbitMQ transports of Task 018, built from the REAL configuration files (in tests the transports are in
 * memory, so the AMQP options never reach the container):
 * - the DSN template of config/services.yaml, with the env values substituted the way %env(urlencode:...)% does
 *   (rawurlencode), so a password with special characters must survive;
 * - the "events" options of config/packages/messenger.yaml (YAML anchors resolved by the parser).
 *
 * Connection::fromDsn() only parses (it connects lazily), so no broker is needed. It has no public getter for the
 * parsed options, so they are read through reflection.
 */
final class AmqpDsnTest extends KernelTestCase
{
    private const string PASSWORD = 'p@ss:w/rd%#?';

    public function testCredentialsWithSpecialCharactersSurviveTheDsn(): void
    {
        $options = $this->privateArray($this->connection('events'), 'connectionOptions');

        self::assertSame('app', $options['login']);
        self::assertSame(self::PASSWORD, $options['password']);
        self::assertSame('rabbitmq', $options['host']);
        self::assertSame(5672, $options['port']);
        self::assertSame('/', $options['vhost']);
        self::assertSame(5.0, (float) $options['confirm_timeout'], 'The relay must wait for publisher confirms.');
    }

    public function testTheEventsTransportDeclaresTheTopologyTheConsumersNeed(): void
    {
        $connection = $this->connection('events');
        $exchange = $this->privateArray($connection, 'exchangeOptions');

        self::assertSame('charging.events', $exchange['name']);
        self::assertSame('topic', $exchange['type']);
        self::assertSame(['alternate-exchange' => 'charging.unroutable'], $exchange['arguments']);
        self::assertSame(['analytics.session-completed', 'notifications.session-completed'], $connection->getQueueNames());

        $queues = $this->privateArray($connection, 'queuesOptions');
        foreach ($queues as $queue) {
            self::assertIsArray($queue);
            self::assertSame(['session.completed'], $queue['binding_keys']);
            self::assertSame('quorum', $queue['arguments']['x-queue-type']);
        }
    }

    public function testConsumerTransportsReadOneQueueEachAndConfirmTheirRetryCopies(): void
    {
        foreach (['events_analytics' => 'analytics.session-completed', 'events_notifications' => 'notifications.session-completed'] as $transport => $queue) {
            $connection = $this->connection($transport);
            self::assertSame([$queue], $connection->getQueueNames());
            // Same declaration as the producer: RabbitMQ refuses a redeclaration with different arguments.
            self::assertSame(['alternate-exchange' => 'charging.unroutable'], $this->privateArray($connection, 'exchangeOptions')['arguments']);
            self::assertSame(5.0, (float) $this->privateArray($connection, 'connectionOptions')['confirm_timeout']);
        }
    }

    public function testTheRabbitMqTransportsAreInMemoryInTests(): void
    {
        self::bootKernel();

        foreach (['events', 'events_analytics', 'events_notifications', 'unroutable'] as $transport) {
            self::assertInstanceOf(InMemoryTransport::class, self::getContainer()->get('messenger.transport.'.$transport));
        }
    }

    private function connection(string $transport): Connection
    {
        $root = \dirname(__DIR__, 2);
        $services = Yaml::parseFile($root.'/config/services.yaml');
        $template = $services['parameters']['app.rabbitmq.dsn'];
        self::assertIsString($template);
        $dsn = strtr($template, [
            '%env(urlencode:RABBITMQ_USER)%' => rawurlencode('app'),
            '%env(urlencode:RABBITMQ_PASSWORD)%' => rawurlencode(self::PASSWORD),
            '%env(RABBITMQ_HOST)%' => 'rabbitmq',
            '%env(RABBITMQ_PORT)%' => '5672',
            '%%' => '%',
        ]);

        $messenger = Yaml::parseFile($root.'/config/packages/messenger.yaml');
        $options = $messenger['framework']['messenger']['transports'][$transport]['options'] ?? null;
        self::assertIsArray($options);

        return Connection::fromDsn($dsn, $options);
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
