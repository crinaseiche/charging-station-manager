<?php

declare(strict_types=1);

namespace App\Telemetry\DynamoDb;

use AsyncAws\DynamoDb\DynamoDbClient;
use AsyncAws\DynamoDb\ValueObject\AttributeValue;
use Psr\Clock\ClockInterface;

/**
 * Read side of the telemetry table (Task 020). Every method is ONE access pattern and uses Query or GetItem on a
 * known key, never Scan:
 *   AP1 page()      a station's readings in a time range, newest first, one page at a time (cursor);
 *   AP2 latest()    a station's latest reading, strongly or eventually consistent;
 *   AP3 dayExport() all readings of one day across stations, through GSI1 (one Query per shard).
 */
final class TelemetryReadings
{
    private const string TIME = '\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z';
    /** Cursor content: the sort key of the last item returned, then the range of the FIRST page (lower, upper). */
    private const string CURSOR_PATTERN = '/^(READING#'.self::TIME.'#[A-Za-z0-9-]{1,36})\|(READING#'.self::TIME.')\|(READING#'.self::TIME.'#~)$/';

    public function __construct(
        private readonly DynamoDbClient $client,
        private readonly TelemetryTable $table,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * AP1. The cursor is opaque to clients: the sort key of the last item returned (DynamoDB's LastEvaluatedKey without
     * the partition key, which comes from the station in the URL, so a cursor can never read another station).
     * The cursor also carries the range of the first page, and a request with a cursor uses THAT range: without it a
     * default window ("the last 24 hours") would move between two requests and a valid cursor could fall outside it.
     * Expired items (TTL) are filtered out: AWS deletes them only eventually, up to days later.
     *
     * @throws InvalidCursorException
     */
    public function page(int $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit, ?string $cursor = null): ReadingPage
    {
        $utc = new \DateTimeZone('UTC');
        $lower = 'READING#'.$from->setTimezone($utc)->format('Y-m-d\TH:i:s\Z');
        // '~' sorts after every character of a reading id, so readings AT $to are included.
        $upper = 'READING#'.$to->setTimezone($utc)->format('Y-m-d\TH:i:s\Z').'#~';
        $stationKey = TelemetryTable::stationKey($stationId);

        $input = [
            'TableName' => $this->table->name(),
            'KeyConditionExpression' => 'PK = :pk AND SK BETWEEN :from AND :to',
            'ExpressionAttributeValues' => [':pk' => ['S' => $stationKey], ':from' => ['S' => $lower], ':to' => ['S' => $upper]],
            'ScanIndexForward' => false,
            'Limit' => $limit,
        ];
        if (null !== $cursor) {
            [$sortKey, $lower, $upper] = $this->decodeCursor($cursor);
            $input['ExpressionAttributeValues'][':from'] = ['S' => $lower];
            $input['ExpressionAttributeValues'][':to'] = ['S' => $upper];
            $input['ExclusiveStartKey'] = ['PK' => ['S' => $stationKey], 'SK' => ['S' => $sortKey]];
        }
        // Applied AFTER Limit (DynamoDB filters what it read), so a page may hold fewer than $limit items.
        $input['FilterExpression'] = 'attribute_not_exists(#expires) OR #expires > :now';
        $input['ExpressionAttributeNames'] = ['#expires' => TelemetryTable::TTL_ATTRIBUTE];
        $input['ExpressionAttributeValues'][':now'] = ['N' => (string) $this->clock->now()->getTimestamp()];

        $result = $this->client->query($input);
        $items = [];
        // true = this page only. Without it, AsyncAws would silently fetch every following page as well.
        foreach ($result->getItems(true) as $item) {
            $items[] = self::reading($item);
        }
        $last = $result->getLastEvaluatedKey();
        $next = isset($last['SK']) ? $this->encodeCursor((string) $last['SK']->getS(), $lower, $upper) : null;

        return new ReadingPage($items, $next);
    }

    /**
     * AP2. Eventually consistent reads cost half and may return a slightly older value; strongly consistent reads
     * see every write acknowledged before the read.
     *
     * @return array{readingId: string, meterWh: int, measuredAt: string, updates: int}|null
     */
    public function latest(int $stationId, bool $consistent): ?array
    {
        $item = $this->client->getItem([
            'TableName' => $this->table->name(),
            'Key' => ['PK' => ['S' => TelemetryTable::stationKey($stationId)], 'SK' => ['S' => TelemetryTable::LATEST_SK]],
            'ConsistentRead' => $consistent,
        ])->getItem();
        if ([] === $item) {
            return null;
        }

        return [
            'readingId' => (string) $item['readingId']->getS(),
            'meterWh' => (int) $item['meterWh']->getN(),
            'measuredAt' => (string) $item['measuredAt']->getS(),
            'updates' => isset($item['updates']) ? (int) $item['updates']->getN() : 0,
        ];
    }

    /**
     * AP3. One Query per shard of the day (GSI1 is always eventually consistent), all pages.
     *
     * @return array<int, int> readings per shard
     */
    public function dayExport(\DateTimeImmutable $day): array
    {
        $perShard = [];
        for ($shard = 0; $shard < TelemetryTable::SHARDS; ++$shard) {
            $input = [
                'TableName' => $this->table->name(),
                'IndexName' => TelemetryTable::GSI1,
                'KeyConditionExpression' => 'GSI1PK = :day',
                'ExpressionAttributeValues' => [':day' => ['S' => 'DAY#'.$day->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d').'#'.$shard]],
                'Select' => 'COUNT',
            ];
            $count = 0;
            do { // a Query returns at most 1 MB per call: follow LastEvaluatedKey until there is none
                $result = $this->client->query($input);
                $count += (int) $result->getCount();
                $input['ExclusiveStartKey'] = $result->getLastEvaluatedKey();
            } while ([] !== $input['ExclusiveStartKey']);
            $perShard[$shard] = $count;
        }

        return $perShard;
    }

    /**
     * @param array<string, AttributeValue> $item
     *
     * @return array{readingId: string, meterWh: int, measuredAt: string}
     */
    private static function reading(array $item): array
    {
        return [
            'readingId' => (string) $item['readingId']->getS(),
            'meterWh' => (int) $item['meterWh']->getN(),
            'measuredAt' => (string) $item['measuredAt']->getS(),
        ];
    }

    private function encodeCursor(string $sortKey, string $lower, string $upper): string
    {
        return rtrim(strtr(base64_encode($sortKey.'|'.$lower.'|'.$upper), '+/', '-_'), '=');
    }

    /**
     * Strict: any change that breaks the format or puts the position outside its range is refused. A cursor can only
     * ever address the caller's own station (the partition key is not in it).
     *
     * @return array{0: string, 1: string, 2: string} sort key, lower bound, upper bound
     *
     * @throws InvalidCursorException
     */
    private function decodeCursor(string $cursor): array
    {
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if (false === $decoded || 1 !== preg_match(self::CURSOR_PATTERN, $decoded, $parts)) {
            throw new InvalidCursorException('The cursor is invalid.');
        }
        [, $sortKey, $lower, $upper] = $parts;
        if ($lower > $upper || $sortKey < $lower || $sortKey > $upper) {
            throw new InvalidCursorException('The cursor is invalid.');
        }

        return [$sortKey, $lower, $upper];
    }
}
