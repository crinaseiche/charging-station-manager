<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\FlagStaleSessions;
use App\Service\StaleSessionDetector;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class FlagStaleSessionsHandler
{
    public function __construct(private readonly StaleSessionDetector $detector)
    {
    }

    public function __invoke(FlagStaleSessions $message): void
    {
        $this->detector->flagStaleSessions();
    }
}
