<?php

declare(strict_types=1);

namespace App\Report;

use App\Api\SessionReportQuery;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Cache-aside in front of the session report (Task 021, ADR-0018).
 *
 *   1. resolve the period (the same validation as before, so the key is never built from invalid input);
 *   2. look the key up in Redis: a HIT returns the stored copy, no SQL at all;
 *   3. on a MISS, compute it from MySQL (SessionReportService), store it with a TTL and the tag "session-report".
 *
 * Invalidation: InvalidateReportCacheHandler clears the tag when a SessionCompleted event arrives (about 1 s after
 * the stop, through RabbitMQ). The 300 s TTL bounds what no event announces (a payment that succeeds later).
 * If Redis is down, the cache adapter logs a warning and the callback runs: the report comes straight from MySQL.
 *
 * Laravel: Cache::tags(['session-report'])->remember($key, 300, fn () => ...) is the same pattern.
 */
final class CachedSessionReports
{
    public const string TAG = 'session-report';

    public function __construct(
        private readonly SessionReportService $reports,
        #[Autowire(service: 'cache.reports')]
        private readonly TagAwareCacheInterface $cache,
    ) {
    }

    /**
     * @param bool|null $cacheHit set to true when the report came from the cache
     *
     * @param-out bool $cacheHit
     *
     * @throws ValidationFailedException
     */
    public function reportFor(SessionReportQuery $query, ?bool &$cacheHit = null): SessionReport
    {
        [$from, $to] = $this->reports->period($query);
        // Only characters allowed in PSR-6 keys: no ":" or "{}()/\@".
        $key = sprintf('session-report.%s.%s.%s', $from->format('Ymd'), $to->format('Ymd'), $query->groupBy->value);

        $cacheHit = true;

        return $this->cache->get($key, function (ItemInterface $item) use ($from, $to, $query, &$cacheHit): SessionReport {
            $cacheHit = false;
            $item->tag([self::TAG]);

            return $this->reports->report($from, $to, $query->groupBy);
        });
    }

    /** Removes every cached report (all periods and groupings). @return bool false if the cache could not be reached */
    public function invalidate(): bool
    {
        return $this->cache->invalidateTags([self::TAG]);
    }
}
