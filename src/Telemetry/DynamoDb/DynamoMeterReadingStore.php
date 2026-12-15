<?php

declare(strict_types=1);

namespace App\Telemetry\DynamoDb;

use App\Message\Telemetry\MeterReadingReported;
use App\Telemetry\MeterReadingRules;
use App\Telemetry\MeterReadingSink;
use AsyncAws\DynamoDb\DynamoDbClient;
use AsyncAws\DynamoDb\Exception\ConditionalCheckFailedException;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stores a meter reading in DynamoDB (Task 020) with two CONDITIONAL writes and no transaction:
 *
 * 1. Put the reading only if its key does not exist yet (attribute_not_exists). The key is deterministic (station,
 *    time, reading id), so a redelivered reading fails the condition: that is the idempotency check, no inbox table.
 * 2. Update the station's LATEST item only if this reading is newer than the stored one. An older (out-of-order) or
 *    repeated reading fails the condition and changes nothing, so "latest" never goes back in time.
 *
 * Step 2 also runs after a duplicate in step 1: if a consumer crashed between the two writes, the redelivery heals it.
 * A failed condition costs a write but is not an error; anything else (network, throttling) is thrown: Messenger retries
 * the message (telemetry transport); the native consumer of Task 019 rejects it without requeue, so it is lost there.
 *
 * Since Task 022 this is the only telemetry store (ADR-0019). TELEMETRY_SKIP_STORE=1 turns storing off: an experiment
 * switch for app:telemetry:bench --skip-store, which measures the broker side alone.
 */
#[AsAlias(MeterReadingSink::class)]
final class DynamoMeterReadingStore implements MeterReadingSink
{
    public function __construct(
        private readonly DynamoDbClient $client,
        private readonly TelemetryTable $table,
        private readonly ClockInterface $clock,
        #[Autowire('%env(bool:TELEMETRY_SKIP_STORE)%')]
        private readonly bool $skipStore = false,
    ) {
    }

    public function store(MeterReadingReported $reading, string $consumer): bool
    {
        $measuredAt = MeterReadingRules::measuredAtUtc($reading);
        if ($this->skipStore) {
            return true;
        }
        $stationKey = TelemetryTable::stationKey($reading->stationId);
        $measured = $measuredAt->format('Y-m-d\TH:i:s\Z');
        $expiresAt = (string) $measuredAt->modify('+'.TelemetryTable::RETENTION_DAYS.' days')->getTimestamp();

        // The charging session (Task 022), only when the reading has one: DynamoDB items need no fixed schema.
        $session = null === $reading->sessionId ? [] : ['sessionId' => ['N' => (string) $reading->sessionId]];
        try {
            $this->client->putItem([
                'TableName' => $this->table->name(),
                'Item' => $session + [
                    'PK' => ['S' => $stationKey],
                    'SK' => ['S' => TelemetryTable::readingKey($measuredAt, $reading->readingId)],
                    'GSI1PK' => ['S' => TelemetryTable::dayShardKey($measuredAt, $reading->readingId)],
                    'GSI1SK' => ['S' => $measured.'#'.$stationKey],
                    'readingId' => ['S' => $reading->readingId],
                    'stationId' => ['N' => (string) $reading->stationId],
                    'meterWh' => ['N' => (string) $reading->meterWh],
                    'measuredAt' => ['S' => $measured],
                    'consumer' => ['S' => $consumer],
                    'storedAt' => ['S' => $this->clock->now()->format(\DATE_ATOM)],
                    TelemetryTable::TTL_ATTRIBUTE => ['N' => $expiresAt],
                ],
                'ConditionExpression' => 'attribute_not_exists(PK)',
            ])->resolve();
            $stored = true;
        } catch (ConditionalCheckFailedException) {
            $stored = false;
        }

        try {
            $this->client->updateItem([
                'TableName' => $this->table->name(),
                'Key' => ['PK' => ['S' => $stationKey], 'SK' => ['S' => TelemetryTable::LATEST_SK]],
                // sessionId is SET or REMOVEd, so "latest" never shows the session of an older reading.
                'UpdateExpression' => 'SET meterWh = :wh, measuredAt = :at, readingId = :id'.([] === $session ? '' : ', sessionId = :session')
                    .' ADD updates :one'.([] === $session ? ' REMOVE sessionId' : ''),
                'ConditionExpression' => 'attribute_not_exists(measuredAt) OR measuredAt < :at',
                'ExpressionAttributeValues' => [
                    ':wh' => ['N' => (string) $reading->meterWh],
                    ':at' => ['S' => $measured],
                    ':id' => ['S' => $reading->readingId],
                    ':one' => ['N' => '1'],
                ] + ([] === $session ? [] : [':session' => $session['sessionId']]),
            ])->resolve();
        } catch (ConditionalCheckFailedException) {
            // Not newer than what is stored: an out-of-order or repeated reading. Nothing to do.
        }

        return $stored;
    }
}
