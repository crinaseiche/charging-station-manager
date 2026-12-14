<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Message\Telemetry\MeterReadingReported;
use App\Telemetry\DynamoDb\DynamoMeterReadingStore;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The sink both telemetry consumers use (Task 020): TELEMETRY_SINK=mysql (default, Task 019) or dynamodb.
 * Read per process from the environment, so a benchmark can start workers with a different sink.
 */
#[AsAlias(MeterReadingSink::class)]
final class ConfiguredMeterReadingSink implements MeterReadingSink
{
    public const array SINKS = ['mysql', 'dynamodb'];

    public function __construct(
        private readonly MeterReadingStore $mysql,
        private readonly DynamoMeterReadingStore $dynamodb,
        #[Autowire('%env(TELEMETRY_SINK)%')]
        private readonly string $sink,
    ) {
    }

    public function name(): string
    {
        return $this->sink;
    }

    public function store(MeterReadingReported $reading, string $consumer): bool
    {
        return match ($this->sink) {
            'mysql' => $this->mysql->store($reading, $consumer),
            'dynamodb' => $this->dynamodb->store($reading, $consumer),
            // A LogicException, not InvalidArgumentException: Messenger then retries instead of treating the reading as invalid.
            default => throw new \LogicException(sprintf('TELEMETRY_SINK must be one of %s, "%s" given.', implode(', ', self::SINKS), $this->sink)),
        };
    }
}
