<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\PurgeExpiredApiTokens;
use App\Security\ApiTokenService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PurgeExpiredApiTokensHandler
{
    public function __construct(private readonly ApiTokenService $tokens)
    {
    }

    public function __invoke(PurgeExpiredApiTokens $message): void
    {
        $this->tokens->purgeExpired();
    }
}
