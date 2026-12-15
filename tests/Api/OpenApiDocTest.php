<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The OpenAPI document is generated from the code, so it cannot drift; these tests make sure it
 * is served and covers every operation of the API.
 */
final class OpenApiDocTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

    private function signedInClient(): \Symfony\Bundle\FrameworkBundle\KernelBrowser
    {
        $client = self::createClient();
        $this->cleanDatabase(self::getContainer()->get(EntityManagerInterface::class)->getConnection());
        $this->loginAs($client, 'ROLE_VIEWER');

        return $client;
    }

    public function testTheOpenApiDocumentDescribesEveryOperation(): void
    {
        $client = $this->signedInClient();
        $client->request('GET', '/api/doc.json');

        self::assertResponseIsSuccessful();
        $document = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertArrayHasKey('openapi', $document);
        self::assertSame('Charging Station Manager API', $document['info']['title']);

        $operations = [];
        foreach ($document['paths'] as $path => $methods) {
            foreach (array_keys($methods) as $method) {
                $operations[] = strtoupper((string) $method).' '.$path;
            }
        }
        sort($operations);

        self::assertSame([
            'DELETE /api/v1/stations/{id}',
            'GET /api/v1/auth/me',
            'GET /api/v1/reports/sessions',
            'GET /api/v1/sessions',
            'GET /api/v1/sessions/{id}',
            'GET /api/v1/sessions/{id}/monitoring',
            'GET /api/v1/sessions/{id}/payment',
            'GET /api/v1/stations',
            'GET /api/v1/stations/{id}',
            'GET /api/v1/stations/{id}/readings',
            'GET /api/v1/stations/{id}/readings/latest',
            'PATCH /api/v1/stations/{id}',
            'POST /api/v1/auth/logout',
            'POST /api/v1/auth/token',
            'POST /api/v1/sessions/{id}/meter-values',
            'POST /api/v1/sessions/{id}/stop',
            'POST /api/v1/stations',
            'POST /api/v1/stations/{id}/sessions',
            'PUT /api/v1/stations/{id}',
        ], $operations);
    }

    public function testTheOccupancyIsDocumented(): void
    {
        $client = $this->signedInClient();
        $client->request('GET', '/api/doc.json');
        $document = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        $parameters = array_column($document['paths']['/api/v1/stations']['get']['parameters'], 'name');
        self::assertContains('occupancy', $parameters);

        $properties = $document['components']['schemas']['StationView']['properties'];
        self::assertArrayHasKey('occupancy', $properties);
        self::assertArrayHasKey('activeSession', $properties);
    }

    public function testSwaggerUiIsServed(): void
    {
        $client = $this->signedInClient();
        $client->request('GET', '/api/doc');

        self::assertResponseIsSuccessful();
    }
}
