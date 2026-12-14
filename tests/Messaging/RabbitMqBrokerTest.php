<?php

declare(strict_types=1);

namespace App\Tests\Messaging;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;

/**
 * Against a REAL RabbitMQ (Task 018): the topology our config relies on, with publisher confirms.
 * - one confirmed publish to a topic exchange reaches every bound quorum queue (fan-out);
 * - a routing key nothing is bound to lands in the alternate exchange's queue instead of being dropped;
 * - a message that is read but not acknowledged goes back to the queue (redelivery).
 *
 * Uses throwaway names (test.<random>.*) and deletes them, so it never touches the application's queues.
 * Broker address from RABBITMQ_HOST/PORT/USER/PASSWORD (Compose sets them in the php container, CI in the job).
 * Skipped when no broker answers, unless REQUIRE_AMQP_TESTS=1 (CI), where a missing broker is a failure.
 */
#[Group('amqp')]
final class RabbitMqBrokerTest extends TestCase
{
    private string $prefix;

    /** @var list<Connection> */
    private array $connections = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('amqp')) {
            self::markTestSkipped('ext-amqp is not installed.');
        }
        $this->prefix = 'test.'.bin2hex(random_bytes(4));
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
    }

    /**
     * @param array<string, array<string, mixed>> $queues
     * @param array<string, mixed>                $exchange
     */
    private function connection(array $exchange, array $queues): Connection
    {
        $dsn = sprintf(
            'amqp://%s:%s@%s:%s/%%2f',
            rawurlencode($this->env('RABBITMQ_USER', 'app')),
            rawurlencode($this->env('RABBITMQ_PASSWORD', 'CHANGE_ME')),
            $this->env('RABBITMQ_HOST', 'rabbitmq'),
            $this->env('RABBITMQ_PORT', '5672'),
        );
        $connection = Connection::fromDsn($dsn, ['exchange' => $exchange, 'queues' => $queues, 'confirm_timeout' => 5]);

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

    private function env(string $name, string $default): string
    {
        $value = getenv($name);

        return \is_string($value) && '' !== $value ? $value : $default;
    }

    /** @return array{0: Connection, 1: Connection, 2: string, 3: string, 4: string} */
    private function topology(): array
    {
        $unroutableExchange = $this->prefix.'.unroutable';
        $unroutableQueue = $this->prefix.'.unroutable-q';
        // The alternate exchange must exist before messages are routed to it.
        $unroutable = $this->connection(['name' => $unroutableExchange, 'type' => 'fanout'], [$unroutableQueue => ['arguments' => ['x-queue-type' => 'quorum']]]);

        $analytics = $this->prefix.'.analytics';
        $notifications = $this->prefix.'.notifications';
        $events = $this->connection(
            ['name' => $this->prefix.'.events', 'type' => 'topic', 'arguments' => ['alternate-exchange' => $unroutableExchange]],
            [
                $analytics => ['binding_keys' => ['session.completed'], 'arguments' => ['x-queue-type' => 'quorum']],
                $notifications => ['binding_keys' => ['session.completed'], 'arguments' => ['x-queue-type' => 'quorum']],
            ],
        );

        return [$events, $unroutable, $analytics, $notifications, $unroutableQueue];
    }

    public function testOneConfirmedPublishReachesEveryBoundQueue(): void
    {
        [$events, , $analytics, $notifications] = $this->topology();

        $events->publish('{"eventId":"a1"}', [], 0, new AmqpStamp('session.completed'));

        foreach ([$analytics, $notifications] as $queue) {
            $message = $events->get($queue);
            self::assertNotNull($message, $queue.' must have received a copy.');
            self::assertSame('{"eventId":"a1"}', $message->getBody());
            self::assertSame(2, $message->getDeliveryMode(), 'Symfony publishes persistent messages.');
            $events->ack($message, $queue);
        }
    }

    public function testAnUnroutableMessageLandsInTheAlternateExchangeQueue(): void
    {
        [$events, $unroutable, $analytics, , $unroutableQueue] = $this->topology();

        $events->publish('{"eventId":"b2"}', [], 0, new AmqpStamp('session.started'));

        self::assertNull($events->get($analytics));
        $message = $unroutable->get($unroutableQueue);
        self::assertNotNull($message, 'Without the alternate exchange this message would have been dropped silently.');
        self::assertSame('{"eventId":"b2"}', $message->getBody());
        $unroutable->ack($message, $unroutableQueue);
    }

    public function testAMessageThatIsNotAcknowledgedIsDeliveredAgain(): void
    {
        [$events, , $analytics] = $this->topology();
        $events->publish('{"eventId":"c3"}', [], 0, new AmqpStamp('session.completed'));

        $first = $events->get($analytics);
        self::assertNotNull($first);
        self::assertFalse($first->isRedelivery());
        // A consumer that dies before acking: its channel closes and RabbitMQ requeues the message.
        $events->clear();

        $again = $events->get($analytics);
        self::assertNotNull($again);
        self::assertSame('{"eventId":"c3"}', $again->getBody());
        self::assertTrue($again->isRedelivery());
        $events->ack($again, $analytics);
    }
}
