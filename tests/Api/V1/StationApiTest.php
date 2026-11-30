<?php

declare(strict_types=1);

namespace App\Tests\Api\V1;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Contract tests of the REST API (/api/v1/stations) against the MySQL test database.
 */
final class StationApiTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

    private const URL = '/api/v1/stations';

    private KernelBrowser $client;
    private string $authorization;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->cleanDatabase($this->entityManager()->getConnection());
        $this->authorization = $this->bearerFor($this->createUser('ROLE_ADMIN'));
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function createStation(
        string $name = 'Central Station',
        string $serialNumber = 'SN-0001',
        StationStatus $status = StationStatus::Active,
        float $power = 22.5,
        string $address = '1 Example Street, Sampletown',
    ): ChargingStation {
        $station = new ChargingStation($name, $serialNumber, $address, $power, $status);
        $this->entityManager()->persist($station);
        $this->entityManager()->flush();

        return $station;
    }

    /**
     * Sends a request and returns the decoded JSON body (an empty array for an empty body).
     *
     * @param array<string, mixed>|string|null $body an array is sent as JSON, a string is sent as is
     *
     * @return array<string, mixed>
     */
    private function api(string $method, string $uri, array|string|null $body = null, string $contentType = 'application/json'): array
    {
        $content = \is_array($body) ? json_encode($body, \JSON_THROW_ON_ERROR) : $body;
        $this->client->request($method, $uri, [], [], ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->authorization], $content);

        $raw = (string) $this->client->getResponse()->getContent();

        return '' === $raw ? [] : json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function validBody(): array
    {
        return [
            'name' => 'Harbour Charger',
            'serialNumber' => 'SN-NEW-1',
            'address' => '5 Quay Road, Sampletown',
            'maxPowerKw' => 150,
            'status' => 'maintenance',
        ];
    }

    private function stationCount(): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM charging_station');
    }

    private function reload(int $id): ChargingStation
    {
        $this->entityManager()->clear();
        $station = $this->entityManager()->find(ChargingStation::class, $id);
        self::assertInstanceOf(ChargingStation::class, $station);

        return $station;
    }

    /**
     * @param array<string, mixed> $problem
     *
     * @return list<string> the fields that have a violation
     */
    private function violationFields(array $problem): array
    {
        self::assertIsArray($problem['violations'] ?? null);

        return array_column($problem['violations'], 'field');
    }

    private function assertProblem(int $status): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    // ---- list ---------------------------------------------------------------------------

    public function testListIsEmptyWithoutStations(): void
    {
        $body = $this->api('GET', self::URL);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([], $body['data']);
        self::assertSame(['page' => 1, 'limit' => 20, 'total' => 0, 'pages' => 0], $body['meta']);
    }

    public function testListReturnsTheStationRepresentationSortedByName(): void
    {
        $this->createStation('Zebra Park', 'SN-Z', StationStatus::Maintenance);
        $this->createStation('Alpha Plaza', 'SN-A');

        $body = $this->api('GET', self::URL);

        self::assertSame(['Alpha Plaza', 'Zebra Park'], array_column($body['data'], 'name'));
        $first = $body['data'][0];
        self::assertSame(
            ['id', 'name', 'serialNumber', 'address', 'maxPowerKw', 'status', 'createdAt', 'updatedAt', 'occupancy', 'activeSession'],
            array_keys($first),
        );
        self::assertSame('SN-A', $first['serialNumber']);
        self::assertSame(22.5, $first['maxPowerKw']);
        self::assertSame('active', $first['status']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $first['createdAt']);
    }

    public function testListIsPaginated(): void
    {
        foreach (['A', 'B', 'C', 'D', 'E'] as $letter) {
            $this->createStation('Station '.$letter, 'SN-'.$letter);
        }

        $body = $this->api('GET', self::URL.'?page=2&limit=2');
        self::assertSame(['Station C', 'Station D'], array_column($body['data'], 'name'));
        self::assertSame(['page' => 2, 'limit' => 2, 'total' => 5, 'pages' => 3], $body['meta']);

        $body = $this->api('GET', self::URL.'?page=3&limit=2');
        self::assertSame(['Station E'], array_column($body['data'], 'name'));

        $body = $this->api('GET', self::URL.'?page=4&limit=2');
        self::assertSame([], $body['data'], 'a page past the end is empty, not an error');
        self::assertSame(5, $body['meta']['total']);
    }

    public function testListFiltersByStatus(): void
    {
        $this->createStation('Active One', 'SN-1', StationStatus::Active);
        $this->createStation('Broken One', 'SN-2', StationStatus::Maintenance);

        $body = $this->api('GET', self::URL.'?status=maintenance');

        self::assertSame(['Broken One'], array_column($body['data'], 'name'));
        self::assertSame(1, $body['meta']['total']);
    }

    public function testListSearchesNameAddressAndSerialNumber(): void
    {
        $this->createStation('Central Station', 'SN-100', address: '1 Main Road');
        $this->createStation('Harbour', 'SN-200', address: '2 Central Square');
        $this->createStation('Airport', 'CENTRAL-300', address: '3 Runway');
        $this->createStation('Unrelated', 'SN-400', address: '4 Elsewhere');

        $body = $this->api('GET', self::URL.'?q=central');

        self::assertSame(['Airport', 'Central Station', 'Harbour'], array_column($body['data'], 'name'));
    }

    public function testListSearchTreatsWildcardsLiterally(): void
    {
        $this->createStation('Plain', 'SN-1');
        $this->createStation('Fifty%', 'SN-2');

        $body = $this->api('GET', self::URL.'?q=%25');

        self::assertSame(['Fifty%'], array_column($body['data'], 'name'));
    }

    public function testListSortsByPowerDescending(): void
    {
        $this->createStation('Low', 'SN-1', power: 7.4);
        $this->createStation('High', 'SN-2', power: 150);
        $this->createStation('Mid', 'SN-3', power: 22);

        $body = $this->api('GET', self::URL.'?sort=-maxPowerKw');

        self::assertSame(['High', 'Mid', 'Low'], array_column($body['data'], 'name'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'page zero' => ['page=0'];
        yield 'page not a number' => ['page=abc'];
        yield 'limit too big' => ['limit=101'];
        yield 'limit zero' => ['limit=0'];
        yield 'unknown status' => ['status=broken'];
        yield 'unknown sort field' => ['sort=address'];
        yield 'page beyond the cap' => ['page=9223372036854775807'];
    }

    #[DataProvider('invalidQueries')]
    public function testListRejectsAnInvalidQuery(string $query): void
    {
        $this->api('GET', self::URL.'?'.$query);

        $this->assertProblem(422);
    }

    // ---- show ---------------------------------------------------------------------------

    public function testShowReturnsTheStation(): void
    {
        $station = $this->createStation();

        $body = $this->api('GET', self::URL.'/'.$station->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame($station->getId(), $body['id']);
        self::assertSame('Central Station', $body['name']);
        self::assertSame('SN-0001', $body['serialNumber']);
    }

    public function testShowOfAnUnknownStationIsAJson404(): void
    {
        $body = $this->api('GET', self::URL.'/999999');

        $this->assertProblem(404);
        self::assertSame(404, $body['status']);
        self::assertSame('Not Found', $body['title']);
        self::assertSame('about:blank', $body['type']);
        self::assertStringNotContainsString('MapEntity', $body['detail'], 'internal class names are not leaked');
    }

    // ---- create -------------------------------------------------------------------------

    public function testCreateSavesTheStationAndAnswers201WithLocation(): void
    {
        $body = $this->api('POST', self::URL, $this->validBody());

        self::assertResponseStatusCodeSame(201);
        $id = $body['id'];
        self::assertIsInt($id);
        self::assertResponseHeaderSame('Location', self::URL.'/'.$id);
        self::assertSame('Harbour Charger', $body['name']);
        self::assertEquals(150, $body['maxPowerKw'], 'JSON has one number type, 150.0 is sent as 150');
        self::assertSame('maintenance', $body['status']);

        $station = $this->reload($id);
        self::assertSame('SN-NEW-1', $station->getSerialNumber());
        self::assertSame(StationStatus::Maintenance, $station->getStatus());
    }

    public function testCreateWithEmptyBodyListsEveryMissingField(): void
    {
        $body = $this->api('POST', self::URL, []);

        $this->assertProblem(422);
        self::assertEqualsCanonicalizing(['name', 'serialNumber', 'address', 'maxPowerKw', 'status'], $this->violationFields($body));
        self::assertSame(0, $this->stationCount());
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidCreateValues(): iterable
    {
        yield 'blank name' => ['name', ''];
        yield 'name too long' => ['name', str_repeat('x', 151)];
        yield 'blank serial number' => ['serialNumber', ''];
        yield 'blank address' => ['address', ''];
        yield 'zero power' => ['maxPowerKw', 0];
        yield 'negative power' => ['maxPowerKw', -7.4];
        yield 'power as text' => ['maxPowerKw', '22'];
        yield 'null power' => ['maxPowerKw', null];
        yield 'null name' => ['name', null];
        yield 'name as number' => ['name', 12];
        yield 'unknown status' => ['status', 'broken'];
        yield 'null status' => ['status', null];
    }

    #[DataProvider('invalidCreateValues')]
    public function testCreateRejectsInvalidValues(string $field, mixed $value): void
    {
        $body = $this->api('POST', self::URL, [$field => $value] + $this->validBody());

        $this->assertProblem(422);
        self::assertSame([$field], $this->violationFields($body));
        self::assertSame(0, $this->stationCount());
    }

    public function testCreateRejectsAnUnknownField(): void
    {
        $body = $this->api('POST', self::URL, ['id' => 99, 'color' => 'red'] + $this->validBody());

        $this->assertProblem(422);
        self::assertEqualsCanonicalizing(['id', 'color'], $this->violationFields($body));
        self::assertSame(0, $this->stationCount());
    }

    public function testCreateRejectsADuplicateSerialNumber(): void
    {
        $this->createStation('Existing', 'SN-NEW-1');

        $body = $this->api('POST', self::URL, $this->validBody());

        $this->assertProblem(422);
        self::assertSame(['serialNumber'], $this->violationFields($body));
        self::assertSame('A charging station with this serial number already exists.', $body['violations'][0]['message']);
        self::assertSame(1, $this->stationCount());
    }

    public function testCreateRejectsMalformedJson(): void
    {
        $this->api('POST', self::URL, '{"name": ');

        $this->assertProblem(400);
    }

    public function testCreateRejectsAnotherContentType(): void
    {
        $this->api('POST', self::URL, 'name=x', 'application/x-www-form-urlencoded');

        $this->assertProblem(415);
    }

    // ---- replace (PUT) ------------------------------------------------------------------

    public function testPutReplacesTheEditableFields(): void
    {
        $station = $this->createStation();
        $id = (int) $station->getId();
        $createdAt = $station->getCreatedAt();
        // Make the stored updatedAt older so the refresh is visible.
        $this->entityManager()->getConnection()->executeStatement('UPDATE charging_station SET updated_at = ? WHERE id = ?', ['2020-01-01 00:00:00', $id]);
        $this->entityManager()->clear();

        $body = $this->api('PUT', self::URL.'/'.$id, [
            'name' => 'Renamed',
            'address' => 'New Address 2',
            'maxPowerKw' => 11,
            'status' => 'inactive',
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Renamed', $body['name']);
        $saved = $this->reload($id);
        self::assertSame('Renamed', $saved->getName());
        self::assertSame('New Address 2', $saved->getAddress());
        self::assertSame(11.0, $saved->getMaxPowerKw());
        self::assertSame(StationStatus::Inactive, $saved->getStatus());
        self::assertSame('SN-0001', $saved->getSerialNumber());
        self::assertSame($createdAt->getTimestamp(), $saved->getCreatedAt()->getTimestamp());
        self::assertGreaterThan(new \DateTimeImmutable('2020-01-01'), $saved->getUpdatedAt());
    }

    public function testPutAcceptsTheUnchangedSerialNumber(): void
    {
        $station = $this->createStation();

        $this->api('PUT', self::URL.'/'.$station->getId(), [
            'name' => 'Same Serial',
            'serialNumber' => 'SN-0001',
            'address' => 'Address 1',
            'maxPowerKw' => 11,
            'status' => 'active',
        ]);

        self::assertResponseStatusCodeSame(200);
    }

    public function testPutRequiresEveryEditableField(): void
    {
        $station = $this->createStation();

        $body = $this->api('PUT', self::URL.'/'.$station->getId(), ['name' => 'Only a name']);

        $this->assertProblem(422);
        self::assertEqualsCanonicalizing(['address', 'maxPowerKw', 'status'], $this->violationFields($body));
        self::assertSame('Central Station', $this->reload((int) $station->getId())->getName());
    }

    public function testPutRejectsChangingTheSerialNumber(): void
    {
        $station = $this->createStation();

        $body = $this->api('PUT', self::URL.'/'.$station->getId(), [
            'name' => 'Name',
            'serialNumber' => 'SN-OTHER',
            'address' => 'Address 1',
            'maxPowerKw' => 11,
            'status' => 'active',
        ]);

        $this->assertProblem(422);
        self::assertSame(['serialNumber'], $this->violationFields($body));
        $saved = $this->reload((int) $station->getId());
        self::assertSame('SN-0001', $saved->getSerialNumber());
        self::assertSame('Central Station', $saved->getName(), 'nothing is saved when the request is rejected');
    }

    public function testPutRejectsInvalidValuesWithoutSavingAnything(): void
    {
        $station = $this->createStation();

        $body = $this->api('PUT', self::URL.'/'.$station->getId(), [
            'name' => 'Valid New Name',
            'address' => 'Address 1',
            'maxPowerKw' => -1,
            'status' => 'active',
        ]);

        $this->assertProblem(422);
        self::assertSame(['maxPowerKw'], $this->violationFields($body));
        self::assertSame('Central Station', $this->reload((int) $station->getId())->getName());
    }

    public function testPutOfAnUnknownStationIs404(): void
    {
        $this->api('PUT', self::URL.'/999999', ['name' => 'x', 'address' => 'x', 'maxPowerKw' => 1, 'status' => 'active']);

        $this->assertProblem(404);
    }

    // ---- update (PATCH) -----------------------------------------------------------------

    public function testPatchChangesOnlyTheSentFields(): void
    {
        $station = $this->createStation();

        $body = $this->api('PATCH', self::URL.'/'.$station->getId(), ['status' => 'maintenance']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('maintenance', $body['status']);
        $saved = $this->reload((int) $station->getId());
        self::assertSame(StationStatus::Maintenance, $saved->getStatus());
        self::assertSame('Central Station', $saved->getName());
        self::assertSame(22.5, $saved->getMaxPowerKw());
    }

    public function testPatchWithAnEmptyObjectChangesNothing(): void
    {
        $station = $this->createStation();

        $body = $this->api('PATCH', self::URL.'/'.$station->getId(), []);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Central Station', $body['name']);
    }

    public function testPatchRejectsAnInvalidValue(): void
    {
        $station = $this->createStation();

        $body = $this->api('PATCH', self::URL.'/'.$station->getId(), ['name' => '']);

        $this->assertProblem(422);
        self::assertSame(['name'], $this->violationFields($body));
        self::assertSame('Central Station', $this->reload((int) $station->getId())->getName());
    }

    public function testPatchRejectsANullValue(): void
    {
        $station = $this->createStation();

        $body = $this->api('PATCH', self::URL.'/'.$station->getId(), ['address' => null]);

        $this->assertProblem(422);
        self::assertSame(['address'], $this->violationFields($body));
    }

    public function testPatchRejectsChangingTheSerialNumberButAcceptsTheSameOne(): void
    {
        $station = $this->createStation();
        $url = self::URL.'/'.$station->getId();

        $this->api('PATCH', $url, ['serialNumber' => 'SN-OTHER']);
        $this->assertProblem(422);

        $this->api('PATCH', $url, ['serialNumber' => 'SN-0001', 'name' => 'Kept Serial']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('Kept Serial', $this->reload((int) $station->getId())->getName());
    }

    public function testPatchCannotSetReadOnlyFields(): void
    {
        $station = $this->createStation();

        $body = $this->api('PATCH', self::URL.'/'.$station->getId(), ['createdAt' => '2000-01-01T00:00:00+00:00']);

        $this->assertProblem(422);
        self::assertSame(['createdAt'], $this->violationFields($body));
    }

    // ---- delete -------------------------------------------------------------------------

    public function testDeleteRemovesTheStation(): void
    {
        $station = $this->createStation();
        $url = self::URL.'/'.$station->getId();

        $body = $this->api('DELETE', $url);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $body);
        self::assertSame(0, $this->stationCount());

        $this->api('DELETE', $url);
        $this->assertProblem(404);
    }

    // ---- generic errors -----------------------------------------------------------------

    public function testAnUnsupportedMethodIsAJson405WithAllowHeader(): void
    {
        $this->api('DELETE', self::URL);

        $this->assertProblem(405);
        self::assertStringContainsString('GET', (string) $this->client->getResponse()->headers->get('Allow'));
    }

    public function testAnUnknownApiPathIsAJson404(): void
    {
        $this->api('GET', '/api/v1/nothing-here');

        $this->assertProblem(404);
    }
}
