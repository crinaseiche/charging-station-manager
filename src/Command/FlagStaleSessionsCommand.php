<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\StaleSessionDetector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Flags charging sessions that have been active for unusually long, for operator review.
 * The scheduler runs the same service every 10 minutes; this command is the manual entry point.
 *
 *   php bin/console app:sessions:flag-stale --dry-run
 *   php bin/console app:sessions:flag-stale --hours=1
 */
#[AsCommand(name: 'app:sessions:flag-stale', description: 'Flag charging sessions that have been active for too long (for operator review)')]
final class FlagStaleSessionsCommand extends Command
{
    public function __construct(private readonly StaleSessionDetector $detector)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('hours', null, InputOption::VALUE_REQUIRED, 'Hours a session may stay active (default: app.session.stale_after_hours)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be flagged; change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $hoursOption = $input->getOption('hours');
        if (null !== $hoursOption && (!\is_string($hoursOption) || !ctype_digit($hoursOption))) {
            $io->error('--hours must be a whole number of hours.');

            return Command::INVALID;
        }

        try {
            $flagged = $this->detector->flagStaleSessions(null === $hoursOption ? null : (int) $hoursOption, (bool) $input->getOption('dry-run'));
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        if ([] === $flagged) {
            $io->success('No stale sessions found.');

            return Command::SUCCESS;
        }

        $io->table(
            ['Session', 'Station', 'Started (UTC)'],
            array_map(static fn ($s): array => [$s->getId(), $s->getStation()->getName(), $s->getStartedAt()->format('Y-m-d H:i:s')], $flagged),
        );
        if (StaleSessionDetector::BATCH_SIZE === \count($flagged)) {
            $io->note(sprintf('Only the oldest %d sessions are handled per run; run the command again for the rest.', StaleSessionDetector::BATCH_SIZE));
        }
        $io->success(sprintf($input->getOption('dry-run') ? '%d session(s) would be flagged (dry run, nothing changed).' : '%d session(s) flagged for review.', \count($flagged)));

        return Command::SUCCESS;
    }
}
