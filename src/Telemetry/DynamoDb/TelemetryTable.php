<?php

declare(strict_types=1);

namespace App\Telemetry\DynamoDb;

use AsyncAws\Core\Exception\Http\ClientException;
use AsyncAws\DynamoDb\DynamoDbClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The telemetry table (Task 020) and its key design, in one place. Single-table design: several item types share
 * one table and are told apart by their keys.
 *
 *   item       PK            SK                                       GSI1PK               GSI1SK
 *   reading    STATION#7     READING#2026-12-14T09:00:00Z#<readingId>  DAY#2026-12-14#<0-3>  <measuredAt>#STATION#7
 *   latest     STATION#7     LATEST
 *
 * PK (partition key) decides WHERE an item lives (its partition); SK (sort key) orders items inside it, so one Query
 * reads a station's readings of a time range in order. GSI1 re-keys the same readings by day for the cross-station
 * export; the day is split over SHARDS partitions (write sharding) so one day is not one hot partition.
 */
final class TelemetryTable
{
    public const int SHARDS = 4;
    public const int RETENTION_DAYS = 30;
    public const string GSI1 = 'GSI1';
    public const string LATEST_SK = 'LATEST';
    public const string TTL_ATTRIBUTE = 'expiresAt';

    public function __construct(
        private readonly DynamoDbClient $client,
        #[Autowire('%env(DYNAMODB_TABLE)%')]
        private readonly string $name,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public static function stationKey(int $stationId): string
    {
        return 'STATION#'.$stationId;
    }

    /** The sort key of a reading: ISO time first, so string order = time order; the reading id makes it unique. */
    public static function readingKey(\DateTimeImmutable $measuredAtUtc, string $readingId): string
    {
        return 'READING#'.$measuredAtUtc->format('Y-m-d\TH:i:s\Z').'#'.$readingId;
    }

    /** A stable shard per reading (crc32 of its id), so a redelivered reading lands on the same shard. */
    public static function dayShardKey(\DateTimeImmutable $measuredAtUtc, string $readingId, int $shards = self::SHARDS): string
    {
        return 'DAY#'.$measuredAtUtc->format('Y-m-d').'#'.(crc32($readingId) % $shards);
    }

    /**
     * Creates the table (on-demand capacity, GSI1) and turns TTL on, unless it already exists.
     *
     * @return bool true if created now, false if it already existed
     */
    public function create(?string $tableName = null): bool
    {
        $tableName ??= $this->name;
        if ($this->client->tableExists(['TableName' => $tableName])->isSuccess()) {
            $this->enableTtl($tableName);

            return false;
        }

        $this->client->createTable([
            'TableName' => $tableName,
            'BillingMode' => 'PAY_PER_REQUEST',
            'AttributeDefinitions' => [
                ['AttributeName' => 'PK', 'AttributeType' => 'S'],
                ['AttributeName' => 'SK', 'AttributeType' => 'S'],
                ['AttributeName' => 'GSI1PK', 'AttributeType' => 'S'],
                ['AttributeName' => 'GSI1SK', 'AttributeType' => 'S'],
            ],
            'KeySchema' => [
                ['AttributeName' => 'PK', 'KeyType' => 'HASH'],
                ['AttributeName' => 'SK', 'KeyType' => 'RANGE'],
            ],
            'GlobalSecondaryIndexes' => [[
                'IndexName' => self::GSI1,
                'KeySchema' => [
                    ['AttributeName' => 'GSI1PK', 'KeyType' => 'HASH'],
                    ['AttributeName' => 'GSI1SK', 'KeyType' => 'RANGE'],
                ],
                'Projection' => ['ProjectionType' => 'ALL'],
            ]],
        ])->resolve();
        $this->client->tableExists(['TableName' => $tableName])->wait();
        $this->enableTtl($tableName);

        return true;
    }

    /** Deletes a table if it exists (tests and lab tables only; the commands never call it on the real table). */
    public function drop(string $tableName): void
    {
        if ($this->client->tableExists(['TableName' => $tableName])->isSuccess()) {
            $this->client->deleteTable(['TableName' => $tableName])->resolve();
            $this->client->tableNotExists(['TableName' => $tableName])->wait();
        }
    }

    private function enableTtl(string $tableName): void
    {
        try {
            $this->client->updateTimeToLive([
                'TableName' => $tableName,
                'TimeToLiveSpecification' => ['Enabled' => true, 'AttributeName' => self::TTL_ATTRIBUTE],
            ])->resolve();
        } catch (ClientException $e) {
            // Turning TTL on twice is refused ("already enabled"): that is the state we want.
            if (!str_contains(strtolower((string) $e->getAwsMessage()), 'already enabled')) {
                throw $e;
            }
        }
    }
}
