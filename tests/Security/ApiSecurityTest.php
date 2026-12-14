<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Security\ApiTokenService;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use App\Tests\Support\RequiresRedis;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Authentication (who are you?) and authorization (what may you do?) of the REST API.
 */
final class ApiSecurityTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;
    use RequiresRedis;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->cleanDatabase($this->entityManager()->getConnection());
    }

    /** Failed logins are counted per e-mail and per client IP in the (persistent) cache: use fresh ones in every test. */
    private function useFreshClientIp(): void
    {
        $this->client->setServerParameter('REMOTE_ADDR', sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254)));
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function createStation(StationStatus $status = StationStatus::Active, string $serial = 'SN-SEC-1'): ChargingStation
    {
        $station = new ChargingStation('Secure Station', $serial, '1 Example Street', 22.5, $status);
        $this->entityManager()->persist($station);
        $this->entityManager()->flush();

        return $station;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $uri, ?array $body = null, ?string $authorization = null): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (null !== $authorization) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }
        $this->client->request($method, $uri, [], [], $server, null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $raw = (string) $this->client->getResponse()->getContent();

        return '' === $raw ? [] : json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
    }

    private function assertProblem(int $status): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    // ---- getting a token ----------------------------------------------------------------

    public function testCorrectCredentialsReturnABearerToken(): void
    {
        $this->createUser('ROLE_OPERATOR', 'op@example.test', 'op-password');

        $body = $this->request('POST', '/api/v1/auth/token', ['email' => 'op@example.test', 'password' => 'op-password']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Bearer', $body['tokenType']);
        self::assertStringStartsWith('csm_', $body['token']);
        self::assertGreaterThan(new \DateTimeImmutable('+50 minutes'), new \DateTimeImmutable($body['expiresAt']));
        self::assertLessThan(new \DateTimeImmutable('+70 minutes'), new \DateTimeImmutable($body['expiresAt']));
    }

    public function testOnlyTheHashOfATokenIsStored(): void
    {
        $this->createUser('ROLE_VIEWER', 'v@example.test', 'v-password');
        $body = $this->request('POST', '/api/v1/auth/token', ['email' => 'v@example.test', 'password' => 'v-password']);

        $stored = $this->entityManager()->getConnection()->fetchOne('SELECT token_hash FROM api_token');

        self::assertNotSame($body['token'], $stored);
        self::assertSame(hash('sha256', $body['token']), $stored);
    }

    public function testPasswordsAreStoredHashed(): void
    {
        $this->createUser('ROLE_VIEWER', 'h@example.test', 'plain-password');

        $stored = $this->entityManager()->getConnection()->fetchOne('SELECT password FROM app_user');

        self::assertNotSame('plain-password', $stored);
        self::assertStringStartsWith('$', $stored);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badLogins(): iterable
    {
        yield 'wrong password' => [['email' => 'op@example.test', 'password' => 'wrong']];
        yield 'unknown user' => [['email' => 'nobody@example.test', 'password' => 'op-password']];
    }

    /**
     * @param array<string, mixed> $credentials
     */
    #[DataProvider('badLogins')]
    public function testBadCredentialsAreRefusedWithAGenericMessage(array $credentials): void
    {
        $this->useFreshClientIp();
        $this->createUser('ROLE_OPERATOR', 'op@example.test', 'op-password');

        $body = $this->request('POST', '/api/v1/auth/token', $credentials);

        $this->assertProblem(401);
        self::assertSame('Invalid credentials.', $body['detail'], 'the answer must not say which part was wrong');
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_token'));
    }

    public function testTooManyFailedLoginsAreThrottled(): void
    {
        self::redisOrSkip(); // the throttling state lives in Redis; without it login throttling fails open (Task 021)
        $this->useFreshClientIp();
        $email = 'throttle-'.bin2hex(random_bytes(4)).'@example.test';
        $this->createUser('ROLE_OPERATOR', $email, 'op-password');

        for ($i = 0; $i < 5; ++$i) {
            $this->request('POST', '/api/v1/auth/token', ['email' => $email, 'password' => 'wrong']);
            self::assertResponseStatusCodeSame(401);
        }

        $this->request('POST', '/api/v1/auth/token', ['email' => $email, 'password' => 'op-password']);

        $this->assertProblem(429);
    }

    // ---- using a token --------------------------------------------------------------------

    public function testNoTokenIsAJson401WithAChallenge(): void
    {
        $this->request('GET', '/api/v1/stations');

        $this->assertProblem(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
    }

    public function testAnInvalidTokenIsRefused(): void
    {
        $this->request('GET', '/api/v1/stations', null, 'Bearer csm_not-a-real-token');

        $this->assertProblem(401);
    }

    public function testAnExpiredTokenIsRefused(): void
    {
        $header = $this->bearerFor($this->createUser('ROLE_VIEWER'));
        $this->entityManager()->getConnection()->executeStatement("UPDATE api_token SET expires_at = '2020-01-01 00:00:00'");
        $this->entityManager()->clear(); // the test's entity manager still holds the old row

        $this->request('GET', '/api/v1/stations', null, $header);

        $this->assertProblem(401);
    }

    public function testARevokedTokenStopsWorking(): void
    {
        $header = $this->bearerFor($this->createUser('ROLE_VIEWER'));
        $this->request('GET', '/api/v1/auth/me', null, $header);
        self::assertResponseStatusCodeSame(200);

        $this->request('POST', '/api/v1/auth/logout', null, $header);
        self::assertResponseStatusCodeSame(204);

        $this->request('GET', '/api/v1/auth/me', null, $header);
        $this->assertProblem(401);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function roleLadders(): iterable
    {
        yield 'admin includes operator and viewer' => ['ROLE_ADMIN', ['ROLE_ADMIN', 'ROLE_OPERATOR', 'ROLE_VIEWER']];
        yield 'operator includes viewer' => ['ROLE_OPERATOR', ['ROLE_OPERATOR', 'ROLE_VIEWER']];
        yield 'viewer is only a viewer' => ['ROLE_VIEWER', ['ROLE_VIEWER']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('roleLadders')]
    public function testMeShowsTheUserAndEveryRoleTheRoleHierarchyGrants(string $role, array $expected): void
    {
        $header = $this->bearerFor($this->createUser($role, 'boss@example.test'));

        $body = $this->request('GET', '/api/v1/auth/me', null, $header);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('boss@example.test', $body['email']);
        self::assertEqualsCanonicalizing($expected, $body['roles']);
    }

    public function testCredentialsThatAreNotSentAsJsonGetA415ProblemNotAServerError(): void
    {
        $this->createUser('ROLE_VIEWER', 'form@example.test', 'form-password');

        // What `curl -d 'email=...&password=...'` sends: a form, which json_login ignores.
        $this->client->request('POST', '/api/v1/auth/token', ['email' => 'form@example.test', 'password' => 'form-password'], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertProblem(415);
        self::assertStringNotContainsString('unexpected', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_token'), 'no token is issued');
    }

    public function testARequestWithoutAnyContentTypeGetsA415Problem(): void
    {
        $this->client->request('POST', '/api/v1/auth/token', [], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertProblem(415);
    }

    // ---- token housekeeping ---------------------------------------------------------------

    public function testAUserCannotHoldMoreThanTheMaximumNumberOfValidTokens(): void
    {
        $user = $this->createUser('ROLE_VIEWER');
        $tokens = self::getContainer()->get(ApiTokenService::class);

        $issued = [];
        for ($i = 0; $i < ApiTokenService::MAX_ACTIVE_TOKENS_PER_USER + 3; ++$i) {
            $issued[] = $tokens->issue($user)['token'];
        }

        self::assertSame(ApiTokenService::MAX_ACTIVE_TOKENS_PER_USER, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_token'));
        self::assertNull($tokens->find($issued[0]), 'the oldest token was revoked');
        self::assertNotNull($tokens->find(end($issued)), 'the newest token works');
    }

    public function testExpiredTokensArePurged(): void
    {
        $user = $this->createUser('ROLE_VIEWER');
        $tokens = self::getContainer()->get(ApiTokenService::class);
        $tokens->issue($user);
        $tokens->issue($user);
        $this->entityManager()->getConnection()->executeStatement("UPDATE api_token SET expires_at = '2020-01-01 00:00:00' ORDER BY id LIMIT 1");
        $this->entityManager()->clear();

        self::assertSame(1, $tokens->purgeExpired());
        self::assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_token'));
    }

    // ---- authorization: the role matrix ---------------------------------------------------

    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function permissions(): iterable
    {
        // role, method, path template ({s} = station id), expected status
        yield 'viewer reads stations' => ['ROLE_VIEWER', 'GET', '/api/v1/stations', 200];
        yield 'viewer reads sessions' => ['ROLE_VIEWER', 'GET', '/api/v1/sessions', 200];
        yield 'viewer cannot create stations' => ['ROLE_VIEWER', 'POST', '/api/v1/stations', 403];
        yield 'viewer cannot patch stations' => ['ROLE_VIEWER', 'PATCH', '/api/v1/stations/{s}', 403];
        yield 'viewer cannot delete stations' => ['ROLE_VIEWER', 'DELETE', '/api/v1/stations/{s}', 403];
        yield 'viewer cannot start sessions' => ['ROLE_VIEWER', 'POST', '/api/v1/stations/{s}/sessions', 403];
        yield 'operator cannot create stations' => ['ROLE_OPERATOR', 'POST', '/api/v1/stations', 403];
        yield 'operator can start sessions' => ['ROLE_OPERATOR', 'POST', '/api/v1/stations/{s}/sessions', 201];
        yield 'operator can patch an active station' => ['ROLE_OPERATOR', 'PATCH', '/api/v1/stations/{s}', 200];
        yield 'operator cannot delete stations' => ['ROLE_OPERATOR', 'DELETE', '/api/v1/stations/{s}', 403];
        yield 'admin can create stations' => ['ROLE_ADMIN', 'POST', '/api/v1/stations', 201];
        yield 'admin can delete stations' => ['ROLE_ADMIN', 'DELETE', '/api/v1/stations/{s}', 204];
    }

    #[DataProvider('permissions')]
    public function testRolesDecideWhatTheApiAllows(string $role, string $method, string $path, int $expected): void
    {
        $station = $this->createStation();
        $header = $this->bearerFor($this->createUser($role));
        $body = match (true) {
            'POST' === $method && '/api/v1/stations' === $path => ['name' => 'New', 'serialNumber' => 'SN-NEW-SEC', 'address' => 'A 1', 'maxPowerKw' => 11, 'status' => 'active'],
            'POST' === $method => ['meterStartWh' => 0],
            'PATCH' === $method => ['name' => 'Renamed'],
            default => null,
        };

        $this->request($method, str_replace('{s}', (string) $station->getId(), $path), $body, $header);

        self::assertResponseStatusCodeSame($expected, sprintf('%s %s as %s', $method, $path, $role));
        if (403 === $expected) {
            self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        }
    }

    public function testAnOperatorCannotChangeAStationInMaintenanceButAnAdminCan(): void
    {
        $station = $this->createStation(StationStatus::Maintenance);
        $url = '/api/v1/stations/'.$station->getId();

        $this->request('PATCH', $url, ['name' => 'Locked?'], $this->bearerFor($this->createUser('ROLE_OPERATOR', 'op@example.test')));
        $this->assertProblem(403);

        $this->request('PATCH', $url, ['name' => 'Released'], $this->bearerFor($this->createUser('ROLE_ADMIN', 'admin@example.test')));
        self::assertResponseStatusCodeSame(200);
    }

    public function testAWebSessionCookieIsNotAcceptedByTheStatelessApi(): void
    {
        $this->useFreshClientIp();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $this->createUser('ROLE_ADMIN', 'web@example.test', 'web-password');

        // A real sign-in through the login form: the browser now holds a session cookie.
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Sign in')->form(['_username' => 'web@example.test', '_password' => 'web-password']));
        $this->client->request('GET', '/stations');
        self::assertResponseIsSuccessful();

        // The API ignores that cookie: it wants a bearer token on every request.
        $this->request('GET', '/api/v1/stations');

        $this->assertProblem(401);
    }

    public function testTheSwaggerDocumentDeclaresTheBearerScheme(): void
    {
        $this->client->loginUser($this->createUser('ROLE_VIEWER'));

        $this->client->request('GET', '/api/doc.json');
        $doc = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame('bearer', $doc['components']['securitySchemes']['bearerAuth']['scheme']);
        self::assertSame([['bearerAuth' => []]], $doc['security']);
        self::assertSame([], $doc['paths']['/api/v1/auth/token']['post']['security'], 'signing in needs no token');
    }
}
