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

        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $result = $this->detector->flagStaleSessions(null === $hoursOption ? null : (int) $hoursOption, $dryRun);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $candidates = $result->candidates;
        if ([] === $candidates) {
            $io->success('No stale sessions found.');

            return Command::SUCCESS;
        }

        $io->table(
            ['Session', 'Station', 'Started (UTC)'],
            array_map(static fn ($s): array => [$s->getId(), $s->getStation()->getName(), $s->getStartedAt()->format('Y-m-d H:i:s')], $candidates),
        );
        if (StaleSessionDetector::BATCH_SIZE === \count($candidates)) {
            $io->note(sprintf('Only the oldest %d sessions are handled per run; run the command again for the rest.', StaleSessionDetector::BATCH_SIZE));
        }

        if ($dryRun) {
            $io->success(sprintf('%d session(s) would be flagged (dry run, nothing changed).', \count($candidates)));
        } elseif ($result->flagged === \count($candidates)) {
            $io->success(sprintf('%d session(s) flagged for review.', $result->flagged));
        } else {
            // Another run flagged some of them first, or they were stopped after they were selected.
            $io->success(sprintf('%d of %d selected session(s) flagged for review (the others were flagged or stopped meanwhile).', $result->flagged, \count($candidates)));
        }

        return Command::SUCCESS;
    }
}
