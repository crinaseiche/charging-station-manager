<?php

declare(strict_types=1);

namespace App\Tests\Messaging;

use App\Message\Event\SessionCompleted;
use App\Messaging\EventId;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * The RabbitMQ transports use JSON (messenger.transport.symfony_serializer). Tests run them in memory, which never
 * serializes, so the round trip is checked here: what the relay publishes must decode into an equal event.
 */
final class EventSerializationTest extends KernelTestCase
{
    public function testSessionCompletedSurvivesTheJsonRoundTrip(): void
    {
        self::bootKernel();
        $serializer = self::getContainer()->get('messenger.transport.symfony_serializer');
        self::assertInstanceOf(SerializerInterface::class, $serializer);

        $event = new SessionCompleted(EventId::generate(), 42, 7, 'SN-JSON', 18_500, 648, 'EUR', '2026-12-14T10:00:00+00:00', '2026-12-14T10:00:01+00:00');
        $encoded = $serializer->encode(new Envelope($event));

        self::assertSame('application/json', $encoded['headers']['Content-Type'] ?? null);
        self::assertStringContainsString('"eventId":"'.$event->eventId.'"', $encoded['body']);
        self::assertEquals($event, $serializer->decode($encoded)->getMessage());
    }
}
