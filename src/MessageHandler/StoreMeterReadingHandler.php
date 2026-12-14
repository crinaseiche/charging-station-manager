<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Telemetry\MeterReadingReported;
use App\Telemetry\MeterReadingStore;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The Messenger consumer of the telemetry queue (`messenger:consume telemetry`): one basic.get per message.
 * Its native counterpart, with broker prefetch, is app:telemetry:consume-native.
 */
#[AsMessageHandler(fromTransport: 'telemetry')]
final class StoreMeterReadingHandler
{
    public const string CONSUMER = 'messenger';

    public function __construct(private readonly MeterReadingStore $store)
    {
    }

    public function __invoke(MeterReadingReported $reading): void
    {
        $this->store->store($reading, self::CONSUMER);
    }
}
