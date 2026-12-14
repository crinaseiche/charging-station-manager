<?php

declare(strict_types=1);

namespace App\Tests\RateLimit;

use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use App\Tests\Support\RequiresRedis;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Per-user API limit (Task 021): token bucket "api_requests", 30 in the test environment (120 otherwise), state in Redis.
 * Buckets are keyed by user id, which never repeats between tests, so tests do not share a bucket.
 */
#[Group('redis')]
final class ApiRateLimitTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;
    use RequiresRedis;

    private const int TEST_LIMIT = 30;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::redisOrSkip();
        $this->client = self::createClient();
        $this->cleanDatabase(self::getContainer()->get(EntityManagerInterface::class)->getConnection());
    }

    /** @phpstan-impure */
    private function me(string $authorization): int
    {
        $this->client->request('GET', '/api/v1/auth/me', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $authorization]);

        return $this->client->getResponse()->getStatusCode();
    }

    public function testEveryResponseTellsTheClientItsBudget(): void
    {
        self::assertSame(200, $this->me($this->bearerFor($this->createUser('ROLE_VIEWER'))));

        $headers = $this->client->getResponse()->headers;
        self::assertSame((string) self::TEST_LIMIT, $headers->get('X-RateLimit-Limit'));
        self::assertSame((string) (self::TEST_LIMIT - 1), $headers->get('X-RateLimit-Remaining'));
        self::assertNotNull($headers->get('X-RateLimit-Reset'));
    }

    public function testTheRequestAfterTheBurstIsA429ProblemWithRetryAfter(): void
    {
        $alice = $this->bearerFor($this->createUser('ROLE_VIEWER', 'alice@example.test'));
        for ($i = 0; $i < self::TEST_LIMIT; ++$i) {
            self::assertSame(200, $this->me($alice), 'request '.($i + 1).' is within the burst');
        }

        self::assertSame(429, $this->me($alice));
        $response = $this->client->getResponse();
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'));
        self::assertSame('0', $response->headers->get('X-RateLimit-Remaining'));

        // Another user has a bucket of their own.
        self::assertSame(200, $this->me($this->bearerFor($this->createUser('ROLE_VIEWER', 'bob@example.test'))));
    }

    public function testAnonymousCallsAreRefusedByTheFirewallBeforeAnyLimit(): void
    {
        $this->client->request('GET', '/api/v1/auth/me', [], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(401);
        self::assertFalse($this->client->getResponse()->headers->has('X-RateLimit-Limit'));
    }
}
