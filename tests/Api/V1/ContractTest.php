<?php

declare(strict_types=1);

namespace App\Tests\Api\V1;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Entity\Invoice;
use App\Entity\Payment;
use App\Enum\StationStatus;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Freezes the public shape of API v1: the names and types of the fields consumers rely on (a subset check: a new
 * optional field does not fail these tests, a removed, renamed or retyped one does; key order is not asserted because
 * JSON object order carries no meaning).
 *
 * If one of these tests fails, a response changed. Adding a field is allowed but must be a conscious decision
 * (update the expected list here and the OpenAPI document); removing or renaming one is a breaking change
 * and needs a new API version or a deprecation period (docs/learning/legacy-code-and-compatibility.md).
 */
final class ContractTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

    private KernelBrowser $client;
    private string $authorization;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->cleanDatabase($entityManager->getConnection());
        $this->authorization = $this->bearerFor($this->createUser('ROLE_ADMIN'));

        $station = new ChargingStation('Contract Station', 'SN-CONTRACT', '1 Example Street', 22.5, StationStatus::Active);
        $entityManager->persist($station);
        $session = new ChargingSession($station, 1000, 35, 'EUR', new \DateTimeImmutable('2026-11-10 09:00:00'));
        $session->complete(26_500, 893, new \DateTimeImmutable('2026-11-10 10:00:00'));
        $entityManager->persist($session);
        $entityManager->flush();
        $payment = new Payment($session, 893, 'EUR', new \DateTimeImmutable('2026-11-10 10:00:00'));
        $payment->markSucceeded('SIM-CONTRACT', new \DateTimeImmutable('2026-11-10 10:00:05'));
        $entityManager->persist($payment);
        $entityManager->flush();
        $entityManager->persist(new Invoice($payment, new \DateTimeImmutable('2026-11-10 10:00:05')));
        $entityManager->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $url): array
    {
        $this->client->request('GET', $url, [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->authorization]);

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function sessionId(): int
    {
        return (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT id FROM charging_session');
    }

    private function stationId(): int
    {
        return (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT id FROM charging_station');
    }

    /**
     * Every listed field must exist with the given JSON type. Extra fields are allowed (additive changes).
     *
     * @param array<string, string> $expected field => 'int'|'float'|'string'|'bool'|'array'
     * @param array<string, mixed>  $actual
     */
    private function assertHasFields(array $expected, array $actual): void
    {
        foreach ($expected as $field => $type) {
            self::assertArrayHasKey($field, $actual, 'field "'.$field.'" disappeared');
            $value = $actual[$field];
            if (null === $value) {
                continue; // nullable fields (for example endedAt of an active session) are checked for presence only
            }
            self::assertSame($type, match (true) {
                \is_int($value) => 'int',
                \is_float($value) => 'float',
                \is_string($value) => 'string',
                \is_bool($value) => 'bool',
                \is_array($value) => 'array',
                default => 'other',
            }, 'field "'.$field.'" changed type');
        }
    }

    public function testTheStationShapeIsFrozen(): void
    {
        $station = $this->get('/api/v1/stations/'.$this->stationId());

        $this->assertHasFields(['id' => 'int', 'name' => 'string', 'serialNumber' => 'string', 'address' => 'string', 'maxPowerKw' => 'float', 'status' => 'string', 'createdAt' => 'string', 'updatedAt' => 'string'], $station);
        self::assertSame('active', $station['status']);
        // Added later (Task 012), additive: the fields above keep their meaning.
        $this->assertHasFields(['occupancy' => 'string'], $station);
        self::assertArrayHasKey('activeSession', $station);
        self::assertNull($station['activeSession']);
    }

    public function testTheListEnvelopeIsFrozen(): void
    {
        $list = $this->get('/api/v1/stations');

        $this->assertHasFields(['data' => 'array', 'meta' => 'array'], $list);
        $this->assertHasFields(['page' => 'int', 'limit' => 'int', 'total' => 'int', 'pages' => 'int'], $list['meta']);
        $this->assertHasFields(['id' => 'int', 'serialNumber' => 'string'], $list['data'][0]);
    }

    public function testTheSessionShapeIsFrozenAndTheDeprecatedFieldsStillWork(): void
    {
        $session = $this->get('/api/v1/sessions/'.$this->sessionId());

        // Fields that existed since Task 004 keep their names and types.
        $this->assertHasFields([
            'id' => 'int', 'station' => 'array', 'status' => 'string', 'startedAt' => 'string', 'endedAt' => 'string',
            'meterStartWh' => 'int', 'meterStopWh' => 'int', 'energyWh' => 'int', 'priceCentsPerKwh' => 'int',
            'currency' => 'string', 'costCents' => 'int',
        ], $session);
        $this->assertHasFields(['id' => 'int', 'name' => 'string', 'serialNumber' => 'string'], $session['station']);
        self::assertSame('completed', $session['status']);
        self::assertSame(25_500, $session['energyWh']);
        self::assertSame(893, $session['costCents']);
        self::assertSame('EUR', $session['currency']);

        // Added later (additive): stale flag (Task 007) and the cost object (Task 009).
        $this->assertHasFields(['stale' => 'bool', 'cost' => 'array'], $session);
        self::assertFalse($session['stale']);
        $this->assertHasFields(['amountCents' => 'int', 'currency' => 'string'], $session['cost']);

        // The deprecated flat field and the new object say the same thing (for a completed session).
        self::assertSame($session['costCents'], $session['cost']['amountCents']);
        self::assertSame($session['currency'], $session['cost']['currency']);
        // A currency exists on an active session too (cost does not): that is why currency is not deprecated.
    }

    public function testAnActiveSessionHasNoCostYetInEitherForm(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $station = $entityManager->getRepository(ChargingStation::class)->findOneBy([]);
        self::assertNotNull($station);
        $active = new ChargingSession($station, 0, 35, 'EUR', new \DateTimeImmutable('-1 hour'));
        $entityManager->persist($active);
        $entityManager->flush();

        $session = $this->get('/api/v1/sessions/'.$active->getId());

        self::assertNull($session['costCents']);
        self::assertNull($session['cost'], 'no cost object while the session is active');
        self::assertSame('EUR', $session['currency'], 'the currency of the price is still there: it is not deprecated');
        self::assertNull($session['energyWh']);
    }

    public function testThePaymentShapeIsFrozen(): void
    {
        $payment = $this->get(sprintf('/api/v1/sessions/%d/payment', $this->sessionId()));

        $this->assertHasFields(['status' => 'string', 'amountCents' => 'int', 'currency' => 'string', 'attempts' => 'int', 'providerReference' => 'string', 'invoice' => 'array'], $payment);
        $this->assertHasFields(['number' => 'string', 'amountCents' => 'int', 'currency' => 'string', 'issuedAt' => 'string'], $payment['invoice']);
    }

    public function testTheErrorShapeIsFrozen(): void
    {
        $error = $this->get('/api/v1/stations/999999');

        $this->assertHasFields(['type' => 'string', 'title' => 'string', 'status' => 'int', 'detail' => 'string'], $error);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    public function testTheReportShapeIsFrozen(): void
    {
        $report = $this->get('/api/v1/reports/sessions?from=2026-11-01&to=2026-11-30');

        $this->assertHasFields(['from' => 'string', 'to' => 'string', 'groupBy' => 'string', 'currency' => 'string', 'totals' => 'array', 'rows' => 'array', 'truncated' => 'bool'], $report);
        $this->assertHasFields(['key' => 'string', 'label' => 'string', 'sessions' => 'int', 'energyWh' => 'int', 'billedCents' => 'int', 'paidCents' => 'int'], $report['rows'][0]);
    }

    public function testTheOpenApiDocumentMarksTheDeprecatedFields(): void
    {
        $this->client->loginUser($this->createUser('ROLE_VIEWER', 'doc@example.test'));
        $this->client->request('GET', '/api/doc.json');
        $doc = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $properties = $doc['components']['schemas']['SessionView']['properties'];
        self::assertTrue($properties['costCents']['deprecated'] ?? false, 'costCents is deprecated in favour of cost.amountCents');
        self::assertArrayNotHasKey('deprecated', $properties['currency'], 'currency stays: it is the currency of the price and exists on active sessions');
        self::assertArrayNotHasKey('deprecated', $properties['cost']);
    }
}
