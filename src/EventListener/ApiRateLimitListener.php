<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Per-user limit on the REST API (Task 021, ADR-0018): token bucket "api_requests" (config/packages/rate_limiter.yaml).
 *
 * Runs after the firewall (priority 0 < 8), so the user is known; anonymous calls were already refused with 401.
 * The bucket key is the user id: an e-mail can change, the id cannot. State lives in Redis, so all `php` instances
 * count the same requests; each check runs under a Redis lock, so two parallel requests cannot both take the last token.
 *
 * Fail open: if Redis (lock or state) is unreachable, the request is allowed and a warning logged. Availability of
 * the API matters more than exact limiting. Login throttling keeps its state in the same Redis, so during an outage
 * password guessing is not throttled either: a documented trade-off (ADR-0018).
 */
final class ApiRateLimitListener
{
    private const string ATTRIBUTE = '_api_rate_limit';

    public function __construct(
        #[Autowire(service: 'limiter.api_requests')]
        private readonly RateLimiterFactoryInterface $apiRequests,
        private readonly Security $security,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !str_starts_with($request->getPathInfo(), '/api/v1/')) {
            return;
        }
        $user = $this->security->getUser();
        // A charge point gateway reports for many stations: its limit is per station (meter_values, Task 022).
        if (!$user instanceof User || \in_array(User::ROLE_CHARGE_POINT, $user->getRoles(), true)) {
            return;
        }

        try {
            $limit = $this->apiRequests->create('user-'.$user->getId())->consume();
        } catch (LockException|\RedisException $e) {
            $this->logger->warning('Rate limiter unavailable, request allowed (fail open).', ['exception' => $e]);

            return;
        }
        $request->attributes->set(self::ATTRIBUTE, $limit);

        if (!$limit->isAccepted()) {
            $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
            throw new TooManyRequestsHttpException($retryAfter, sprintf('Too many requests. Try again in %d seconds.', $retryAfter));
        }
    }

    /** Lets clients pace themselves: the same headers on every limited response, 429 included. */
    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $limit = $event->getRequest()->attributes->get(self::ATTRIBUTE);
        if (!$limit instanceof RateLimit) {
            return;
        }
        $event->getResponse()->headers->add([
            'X-RateLimit-Limit' => (string) $limit->getLimit(),
            'X-RateLimit-Remaining' => (string) $limit->getRemainingTokens(),
            // Unix time at which the next token is available (now if one is left), not when the bucket is full again.
            'X-RateLimit-Reset' => (string) $limit->getRetryAfter()->getTimestamp(),
        ]);
    }
}
