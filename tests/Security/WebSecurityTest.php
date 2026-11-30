<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Authentication and authorization of the web interface and of Swagger UI (session based).
 */
final class WebSecurityTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Stateless CSRF protection of the login form checks that the request comes from the same origin.
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        // Failed logins are counted per client IP in the (persistent) cache: use a fresh IP in every test.
        $this->client->setServerParameter('REMOTE_ADDR', sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254)));
        $this->cleanDatabase(self::getContainer()->get(EntityManagerInterface::class)->getConnection());
    }

    private function createStation(StationStatus $status = StationStatus::Active): ChargingStation
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $station = new ChargingStation('Web Secure', 'SN-WEB-SEC', '1 Example Street', 22.5, $status);
        $entityManager->persist($station);
        $entityManager->flush();

        return $station;
    }

    // ---- anonymous visitors ---------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedPages(): iterable
    {
        yield 'home' => ['/'];
        yield 'station list' => ['/stations'];
        yield 'new station' => ['/stations/new'];
        yield 'session list' => ['/sessions'];
        yield 'swagger ui' => ['/api/doc'];
        yield 'openapi document' => ['/api/doc.json'];
    }

    #[DataProvider('protectedPages')]
    public function testAnonymousVisitorsAreSentToTheLoginPage(string $url): void
    {
        $this->client->request('GET', $url);

        self::assertResponseRedirects('http://localhost/login');
    }

    public function testTheLoginPageIsPublic(): void
    {
        $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="_username"]');
        self::assertSelectorExists('input[name="_csrf_token"]');
    }

    // ---- signing in -----------------------------------------------------------------------

    public function testSigningInWithTheLoginForm(): void
    {
        $this->createUser('ROLE_VIEWER', 'viewer@example.test', 'viewer-password');

        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Sign in')->form(['_username' => 'viewer@example.test', '_password' => 'viewer-password']));
        self::assertResponseRedirects();
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.site-header .user', 'viewer@example.test');
    }

    public function testAWrongPasswordShowsAnErrorAndSignsNobodyIn(): void
    {
        $this->createUser('ROLE_VIEWER', 'viewer@example.test', 'viewer-password');

        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Sign in')->form(['_username' => 'viewer@example.test', '_password' => 'nope']));
        $this->client->followRedirect();

        self::assertSelectorExists('.flash-error');
        $this->client->request('GET', '/stations');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testSigningOutEndsTheSession(): void
    {
        $this->loginAs($this->client, 'ROLE_ADMIN');
        $crawler = $this->client->request('GET', '/stations');
        self::assertResponseIsSuccessful();

        // The "Sign out" button of the page is a POST form that carries the CSRF token.
        $this->client->submit($crawler->selectButton('Sign out')->form());
        self::assertResponseRedirects();

        $this->client->request('GET', '/stations');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testALogoutLinkOnAForeignPageCannotSignAUserOut(): void
    {
        $this->loginAs($this->client, 'ROLE_ADMIN');

        // What <img src="https://our-host/logout"> or a link on another site causes: a GET without a token.
        $this->client->request('GET', '/logout');
        self::assertResponseStatusCodeSame(405);

        $this->client->request('GET', '/stations');
        self::assertResponseIsSuccessful('the session is still alive');
    }

    public function testALogoutPostWithoutAValidCsrfTokenIsRefusedAndKeepsTheSession(): void
    {
        $this->loginAs($this->client, 'ROLE_ADMIN');

        $this->client->request('POST', '/logout');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/logout', ['_csrf_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/stations');
        self::assertResponseIsSuccessful('the session is still alive');
    }

    /**
     * Regression (found by the QA agent, Task 015): once a Symfony form (e.g. new station) has used the double-submit
     * CSRF check, the session remembers it and refuses a later token that lacks it. The hand-written login and logout
     * forms therefore must carry the csrf-protection Stimulus controller, which adds the double-submit cookie and token.
     * PHPUnit cannot run that JavaScript, so this test guards the markup it depends on.
     */
    public function testHandWrittenCsrfFormsLoadTheCsrfProtectionController(): void
    {
        $this->client->request('GET', '/login');
        self::assertSelectorExists('form[action="/login"] input[name="_csrf_token"][data-controller="csrf-protection"]');

        $this->loginAs($this->client, 'ROLE_ADMIN');
        $this->client->request('GET', '/stations');
        self::assertSelectorExists('form[action="/logout"] input[name="_csrf_token"][data-controller="csrf-protection"]');
    }

    // ---- what each role may do -------------------------------------------------------------

    public function testAViewerCanReadButSeesNoActionButtons(): void
    {
        $station = $this->createStation();
        $this->loginAs($this->client, 'ROLE_VIEWER');

        $this->client->request('GET', '/stations');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a:contains("New station")');
        self::assertSelectorNotExists('a:contains("Edit")');
        self::assertSelectorNotExists('a:contains("Delete")');

        $this->client->request('GET', '/stations/'.$station->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('button:contains("Start session")');
        self::assertSelectorNotExists('a:contains("Edit")');
    }

    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function webPermissions(): iterable
    {
        // role, method, url template ({s}), expected status
        yield 'viewer cannot open the new-station form' => ['ROLE_VIEWER', 'GET', '/stations/new', 403];
        yield 'operator cannot open the new-station form' => ['ROLE_OPERATOR', 'GET', '/stations/new', 403];
        yield 'admin opens the new-station form' => ['ROLE_ADMIN', 'GET', '/stations/new', 200];
        yield 'viewer cannot edit' => ['ROLE_VIEWER', 'GET', '/stations/{s}/edit', 403];
        yield 'operator can edit an active station' => ['ROLE_OPERATOR', 'GET', '/stations/{s}/edit', 200];
        yield 'operator cannot open the delete page' => ['ROLE_OPERATOR', 'GET', '/stations/{s}/delete', 403];
        yield 'admin opens the delete page' => ['ROLE_ADMIN', 'GET', '/stations/{s}/delete', 200];
        yield 'viewer cannot start a session' => ['ROLE_VIEWER', 'POST', '/stations/{s}/sessions', 403];
    }

    #[DataProvider('webPermissions')]
    public function testRolesDecideWhatTheWebInterfaceAllows(string $role, string $method, string $url, int $expected): void
    {
        $station = $this->createStation();
        $this->loginAs($this->client, $role);

        $this->client->request($method, str_replace('{s}', (string) $station->getId(), $url));

        self::assertResponseStatusCodeSame($expected);
    }

    public function testAnOperatorCannotEditAStationInMaintenance(): void
    {
        $station = $this->createStation(StationStatus::Maintenance);
        $this->loginAs($this->client, 'ROLE_OPERATOR');

        $this->client->request('GET', '/stations/'.$station->getId().'/edit');

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnOperatorSeesTheStartFormAndTheEditButtonOfAnActiveStation(): void
    {
        $station = $this->createStation();
        $this->loginAs($this->client, 'ROLE_OPERATOR');

        $this->client->request('GET', '/stations/'.$station->getId());

        self::assertSelectorExists('button:contains("Start session")');
        self::assertSelectorExists('a:contains("Edit")');
        self::assertSelectorNotExists('a:contains("Delete")');
    }

    public function testASignedInViewerCanOpenSwaggerUi(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');

        $this->client->request('GET', '/api/doc');

        self::assertResponseIsSuccessful();
    }
}
