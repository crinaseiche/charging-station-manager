<?php

declare(strict_types=1);

namespace App\Messaging\Notification;

use App\Message\Event\SessionCompleted;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Deterministic stand-in for an e-mail/SMS provider, driven by the station serial (like the PAY-* payment simulation):
 * - NOTIFY-FLAKY: the first two attempts per event fail temporarily, the third succeeds (retries);
 * - NOTIFY-DOWN:  always fails temporarily (retries exhausted, the message ends in events_failed);
 * - NOTIFY-SLOW:  takes a while (to watch an unacked message and kill the consumer mid-message);
 * - anything else succeeds.
 * The serial is read at processing time, so renaming a station "repairs" it before a replay.
 * Attempts are counted in the application cache: good enough for a simulation, not a production pattern.
 */
final class SimulatedNotificationSender implements NotificationSender
{
    private const int FLAKY_FAILURES = 2;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
        #[Autowire('%app.notification.slow_seconds%')]
        private readonly int $slowSeconds,
    ) {
    }

    public function sendReceipt(SessionCompleted $event, string $stationSerial): string
    {
        if (str_contains($stationSerial, 'NOTIFY-DOWN')) {
            throw new TemporaryNotificationException(sprintf('Simulated provider outage for station %s.', $stationSerial));
        }

        if (str_contains($stationSerial, 'NOTIFY-FLAKY')) {
            $attempt = $this->nextAttempt($event->eventId);
            if ($attempt <= self::FLAKY_FAILURES) {
                throw new TemporaryNotificationException(sprintf('Simulated temporary failure, attempt %d.', $attempt));
            }
        }

        if (str_contains($stationSerial, 'NOTIFY-SLOW')) {
            $this->logger->info('Simulated slow notification: sleeping {seconds} s.', ['seconds' => $this->slowSeconds]);
            sleep($this->slowSeconds);
        }

        return sprintf(
            'Receipt: session %d at station %s, %.3f kWh, %d %s.',
            $event->sessionId,
            $stationSerial,
            $event->energyWh / 1000,
            $event->costCents,
            $event->currency,
        );
    }

    private function nextAttempt(string $eventId): int
    {
        $item = $this->cache->getItem('notification_attempts_'.$eventId);
        $previous = $item->get();
        $attempt = (\is_int($previous) ? $previous : 0) + 1;
        $this->cache->save($item->set($attempt)->expiresAfter(3600));

        return $attempt;
    }
}
