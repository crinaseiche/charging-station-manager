<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * End-to-end tests of the station management pages against the MySQL test database.
 */
final class StationControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Stateless form CSRF protection checks that the request comes from the same origin.
        // A real browser sends this header; the test client has to do it explicitly.
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');

        // Sessions first: they reference stations (foreign key).
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM charging_session');
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM charging_station');
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function createStation(
        string $name = 'Central Station',
        string $serialNumber = 'SN-0001',
        StationStatus $status = StationStatus::Active,
    ): ChargingStation {
        $station = new ChargingStation($name, $serialNumber, '1 Example Street, Sampletown', 22.5, $status);
        $this->entityManager()->persist($station);
        $this->entityManager()->flush();

        return $station;
    }

    private function stationCount(): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM charging_station');
    }

    private function findBySerial(string $serialNumber): ?ChargingStation
    {
        $this->entityManager()->clear();

        return $this->entityManager()->getRepository(ChargingStation::class)->findOneBy(['serialNumber' => $serialNumber]);
    }

    // ---- home and list ------------------------------------------------------------------

    public function testHomeRedirectsToTheList(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects('/stations');
    }

    public function testListShowsAnEmptyStateWithoutStations(): void
    {
        $this->client->request('GET', '/stations');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.empty', 'No charging stations yet.');
        self::assertSelectorNotExists('table');
    }

    public function testListShowsStationsSortedByName(): void
    {
        $this->createStation('Zebra Park', 'SN-Z', StationStatus::Maintenance);
        $this->createStation('Alpha Plaza', 'SN-A');

        $crawler = $this->client->request('GET', '/stations');

        self::assertResponseIsSuccessful();
        $names = $crawler->filter('tbody tr td:first-child')->each(static fn ($cell): string => trim($cell->text()));
        self::assertSame(['Alpha Plaza', 'Zebra Park'], $names);
        self::assertSelectorTextContains('tbody', 'SN-Z');
        self::assertSelectorTextContains('tbody', 'Maintenance');
    }

    // ---- show ---------------------------------------------------------------------------

    public function testShowDisplaysTheStationDetails(): void
    {
        $station = $this->createStation();

        $this->client->request('GET', '/stations/'.$station->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Central Station');
        self::assertSelectorTextContains('.details', 'SN-0001');
        self::assertSelectorTextContains('.details', '1 Example Street, Sampletown');
        self::assertSelectorTextContains('.details', '22.5 kW');
        self::assertSelectorTextContains('.badge', 'Active');
    }

    public function testUnknownStationsAnswerWith404(): void
    {
        foreach (['/stations/999999', '/stations/999999/edit', '/stations/999999/delete'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }

        $this->client->request('POST', '/stations/999999/delete', ['_token' => 'whatever']);
        self::assertResponseStatusCodeSame(404);
    }

    // ---- create -------------------------------------------------------------------------

    public function testCreateWithValidDataSavesTheStation(): void
    {
        $crawler = $this->client->request('GET', '/stations/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Create station')->form([
            'charging_station[name]' => 'Harbour Charger',
            'charging_station[serialNumber]' => 'SN-NEW-1',
            'charging_station[address]' => '5 Quay Road, Sampletown',
            'charging_station[maxPowerKw]' => '150',
            'charging_station[status]' => 'maintenance',
        ]);
        $this->client->submit($form);

        $station = $this->findBySerial('SN-NEW-1');
        self::assertInstanceOf(ChargingStation::class, $station);
        self::assertResponseRedirects('/stations/'.$station->getId());
        self::assertSame('Harbour Charger', $station->getName());
        self::assertSame('5 Quay Road, Sampletown', $station->getAddress());
        self::assertSame(150.0, $station->getMaxPowerKw());
        self::assertSame(StationStatus::Maintenance, $station->getStatus());

        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Charging station "Harbour Charger" was created.');
    }

    public function testCreateWithEmptyFieldsShowsErrorsAndSavesNothing(): void
    {
        $crawler = $this->client->request('GET', '/stations/new');
        $form = $crawler->selectButton('Create station')->form([
            'charging_station[name]' => '',
            'charging_station[serialNumber]' => '',
            'charging_station[address]' => '',
            'charging_station[maxPowerKw]' => '',
        ]);
        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->stationCount());
        foreach (['name', 'serialNumber', 'address'] as $field) {
            $errors = $crawler->filterXPath(sprintf('//div[*[@id="charging_station_%s"]]/ul/li', $field));
            self::assertSame('This value should not be blank.', trim($errors->text()), $field.' error is shown next to the field');
        }
        self::assertSelectorTextContains('form', 'This value should be positive.');
        self::assertSelectorTextContains('form', 'This value should not be blank.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonPositivePowers(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-7.4'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonPositivePowers')]
    public function testCreateRejectsNonPositivePower(string $power): void
    {
        $crawler = $this->client->request('GET', '/stations/new');
        $form = $crawler->selectButton('Create station')->form([
            'charging_station[name]' => 'Name',
            'charging_station[serialNumber]' => 'SN-POWER',
            'charging_station[address]' => 'Address 1',
            'charging_station[maxPowerKw]' => $power,
            'charging_station[status]' => 'active',
        ]);
        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('This value should be positive.', trim($crawler->filterXPath('//div[*[@id="charging_station_maxPowerKw"]]/ul/li')->text()));
        self::assertSame(0, $this->stationCount());
    }

    public function testCreateRejectsADuplicateSerialNumber(): void
    {
        $this->createStation('Existing', 'SN-DUP');

        $crawler = $this->client->request('GET', '/stations/new');
        $form = $crawler->selectButton('Create station')->form([
            'charging_station[name]' => 'Second',
            'charging_station[serialNumber]' => 'SN-DUP',
            'charging_station[address]' => 'Address 2',
            'charging_station[maxPowerKw]' => '11',
            'charging_station[status]' => 'active',
        ]);
        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(
            'A charging station with this serial number already exists.',
            trim($crawler->filterXPath('//div[*[@id="charging_station_serialNumber"]]/ul/li')->text()),
        );
        self::assertSame(1, $this->stationCount());
    }

    public function testCreateRejectsAnInvalidStatus(): void
    {
        $crawler = $this->client->request('GET', '/stations/new');
        $form = $crawler->selectButton('Create station')->form();
        $values = $form->getPhpValues();
        $values['charging_station']['name'] = 'Name';
        $values['charging_station']['serialNumber'] = 'SN-STATUS';
        $values['charging_station']['address'] = 'Address 1';
        $values['charging_station']['maxPowerKw'] = '11';
        $values['charging_station']['status'] = 'broken';

        $this->client->request('POST', '/stations/new', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->stationCount());
    }

    public function testCreateWithoutAnyStatusIsRejected(): void
    {
        $crawler = $this->client->request('GET', '/stations/new');
        $form = $crawler->selectButton('Create station')->form();
        $values = $form->getPhpValues();
        $values['charging_station']['name'] = 'Name';
        $values['charging_station']['serialNumber'] = 'SN-NOSTATUS';
        $values['charging_station']['address'] = 'Address 1';
        $values['charging_station']['maxPowerKw'] = '11';
        $values['charging_station']['status'] = '';

        $crawler = $this->client->request('POST', '/stations/new', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('This value should not be blank.', trim($crawler->filterXPath('//div[*[@id="charging_station_status"]]/ul/li')->text()));
        self::assertSame(0, $this->stationCount());
    }

    // ---- edit ---------------------------------------------------------------------------

    public function testEditFormIsPrefilledAndHasNoSerialNumberInput(): void
    {
        $station = $this->createStation();

        $crawler = $this->client->request('GET', '/stations/'.$station->getId().'/edit');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#charging_station_serialNumber');
        self::assertSelectorTextContains('.readonly', 'SN-0001');
        $values = $crawler->selectButton('Save changes')->form()->getPhpValues();
        self::assertSame('Central Station', $values['charging_station']['name']);
        self::assertSame('22.5', $values['charging_station']['maxPowerKw']);
        self::assertSame('active', $values['charging_station']['status']);
    }

    public function testEditSavesChangesAndKeepsTheSerialNumber(): void
    {
        $station = $this->createStation();
        $id = $station->getId();
        // Backdate both timestamps: MySQL stores whole seconds, so this makes the comparison deterministic.
        $this->entityManager()->getConnection()->executeStatement(
            "UPDATE charging_station SET created_at = '2000-01-01 00:00:00', updated_at = '2000-01-01 00:00:00' WHERE id = ?",
            [$id],
        );

        $crawler = $this->client->request('GET', '/stations/'.$id.'/edit');
        $form = $crawler->selectButton('Save changes')->form([
            'charging_station[name]' => 'Renamed Station',
            'charging_station[address]' => '9 New Street, Sampletown',
            'charging_station[maxPowerKw]' => '50',
            'charging_station[status]' => 'inactive',
        ]);
        $this->client->submit($form);

        self::assertResponseRedirects('/stations/'.$id);
        $this->entityManager()->clear();
        $saved = $this->entityManager()->find(ChargingStation::class, $id);
        self::assertInstanceOf(ChargingStation::class, $saved);
        self::assertSame('Renamed Station', $saved->getName());
        self::assertSame('9 New Street, Sampletown', $saved->getAddress());
        self::assertSame(50.0, $saved->getMaxPowerKw());
        self::assertSame(StationStatus::Inactive, $saved->getStatus());
        self::assertSame('SN-0001', $saved->getSerialNumber());
        self::assertSame('2000-01-01 00:00:00', $saved->getCreatedAt()->format('Y-m-d H:i:s'), 'createdAt is not touched by an edit');
        self::assertGreaterThan(new \DateTimeImmutable('2020-01-01'), $saved->getUpdatedAt(), 'updatedAt is refreshed by an edit');

        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Charging station "Renamed Station" was updated.');
    }

    public function testEditWithInvalidDataShowsErrorsAndChangesNothing(): void
    {
        $station = $this->createStation();

        $crawler = $this->client->request('GET', '/stations/'.$station->getId().'/edit');
        $form = $crawler->selectButton('Save changes')->form([
            'charging_station[name]' => '',
            'charging_station[maxPowerKw]' => '-1',
        ]);
        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('This value should not be blank.', trim($crawler->filterXPath('//div[*[@id="charging_station_name"]]/ul/li')->text()));
        self::assertSame('This value should be positive.', trim($crawler->filterXPath('//div[*[@id="charging_station_maxPowerKw"]]/ul/li')->text()));

        $this->entityManager()->clear();
        $unchanged = $this->entityManager()->find(ChargingStation::class, $station->getId());
        self::assertInstanceOf(ChargingStation::class, $unchanged);
        self::assertSame('Central Station', $unchanged->getName());
        self::assertSame(22.5, $unchanged->getMaxPowerKw());
    }

    public function testEditCannotChangeTheSerialNumber(): void
    {
        $station = $this->createStation();

        $crawler = $this->client->request('GET', '/stations/'.$station->getId().'/edit');
        $values = $crawler->selectButton('Save changes')->form()->getPhpValues();
        $values['charging_station']['serialNumber'] = 'SN-HACKED';

        $this->client->request('POST', '/stations/'.$station->getId().'/edit', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->findBySerial('SN-HACKED'));
        self::assertInstanceOf(ChargingStation::class, $this->findBySerial('SN-0001'));
    }

    // ---- delete -------------------------------------------------------------------------

    public function testDeletePageAsksForConfirmationAndDeletesNothing(): void
    {
        $station = $this->createStation();

        $this->client->request('GET', '/stations/'.$station->getId().'/delete');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Do you really want to delete Central Station');
        self::assertSelectorExists('button.button-danger');
        self::assertSame(1, $this->stationCount());
    }

    public function testConfirmedDeleteRemovesTheStation(): void
    {
        $station = $this->createStation();
        $this->createStation('Other', 'SN-OTHER');

        $crawler = $this->client->request('GET', '/stations/'.$station->getId().'/delete');
        $this->client->submit($crawler->selectButton('Delete station')->form());

        self::assertResponseRedirects('/stations');
        self::assertNull($this->findBySerial('SN-0001'));
        self::assertInstanceOf(ChargingStation::class, $this->findBySerial('SN-OTHER'));

        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Charging station "Central Station" was deleted.');
    }

    public function testDeleteWithAnInvalidTokenKeepsTheStation(): void
    {
        $station = $this->createStation();

        $this->client->request('POST', '/stations/'.$station->getId().'/delete', ['_token' => 'invalid']);

        self::assertResponseRedirects('/stations/'.$station->getId().'/delete');
        self::assertSame(1, $this->stationCount());

        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'the charging station was not deleted');
    }
}
