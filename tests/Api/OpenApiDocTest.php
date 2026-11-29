<?php

declare(strict_types=1);

namespace App\Tests\Api;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The OpenAPI document is generated from the code, so it cannot drift; these tests make sure it
 * is served and covers every operation of the API.
 */
final class OpenApiDocTest extends WebTestCase
{
    public function testTheOpenApiDocumentDescribesEveryOperation(): void
    {
        $client = self::createClient();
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
            'GET /api/v1/sessions',
            'GET /api/v1/sessions/{id}',
            'GET /api/v1/sessions/{id}/payment',
            'GET /api/v1/stations',
            'GET /api/v1/stations/{id}',
            'PATCH /api/v1/stations/{id}',
            'POST /api/v1/sessions/{id}/stop',
            'POST /api/v1/stations',
            'POST /api/v1/stations/{id}/sessions',
            'PUT /api/v1/stations/{id}',
        ], $operations);
    }

    public function testSwaggerUiIsServed(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/doc');

        self::assertResponseIsSuccessful();
    }
}
