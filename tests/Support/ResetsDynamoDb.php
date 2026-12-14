<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Telemetry\DynamoDb\TelemetryTable;
use AsyncAws\Core\Exception\Exception as AwsException;

/**
 * Recreates the DynamoDB TEST table (DYNAMODB_TABLE in .env.test, never the development table) before a test.
 * Without DynamoDB Local the test is skipped, unless REQUIRE_DYNAMODB_TESTS=1 (CI), where it fails.
 * Requires a Symfony test case (self::getContainer()).
 */
trait ResetsDynamoDb
{
    private function resetTelemetryTable(): TelemetryTable
    {
        $table = self::getContainer()->get(TelemetryTable::class);
        if (!str_ends_with($table->name(), '-test')) {
            self::fail(sprintf('Refusing to reset "%s": tests only use a table whose name ends in -test.', $table->name()));
        }
        try {
            $table->drop($table->name());
            $table->create();
        } catch (AwsException $e) {
            if ('1' === getenv('REQUIRE_DYNAMODB_TESTS')) {
                throw $e;
            }
            self::markTestSkipped('DynamoDB Local not reachable: '.$e->getMessage());
        }

        return $table;
    }
}
