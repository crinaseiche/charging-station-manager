<?php

declare(strict_types=1);

namespace App\Command;

use App\Security\ApiTokenService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes expired API tokens. The scheduler runs the same code every hour (see App\Scheduler\MainSchedule).
 */
#[AsCommand(name: 'app:tokens:purge-expired', description: 'Delete expired API tokens')]
final class PurgeExpiredTokensCommand extends Command
{
    public function __construct(private readonly ApiTokenService $tokens)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $deleted = $this->tokens->purgeExpired();
        $io->success(sprintf('%d expired API token(s) deleted.', $deleted));

        return Command::SUCCESS;
    }
}
