<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Event\SessionCompleted;
use App\Report\CachedSessionReports;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Event-driven cache invalidation (Task 021): a completed session changes the report, so every cached report is
 * dropped. Runs in the analytics consumer next to ProjectSessionEnergyHandler (two handlers, one message).
 * Idempotent by nature: invalidating twice is harmless, so no inbox entry is needed.
 * A failure is logged, not thrown: a retry could not reach Redis either, and the TTL ends the staleness anyway.
 */
#[AsMessageHandler(fromTransport: 'events_analytics')]
final class InvalidateReportCacheHandler
{
    public function __construct(
        private readonly CachedSessionReports $reports,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(SessionCompleted $event): void
    {
        if (!$this->reports->invalidate()) {
            $this->logger->warning('The report cache could not be invalidated; cached reports expire within their TTL.', ['eventId' => $event->eventId]);
        }
    }
}
