<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\EnergyBackfill;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * One-off data migration: fills charging_session.energy_wh for sessions completed before the column existed.
 * Safe to run repeatedly. Verify with --dry-run until it reports 0 remaining.
 *
 *   php bin/console app:sessions:backfill-energy --dry-run
 *   php bin/console app:sessions:backfill-energy --batch-size=1000
 */
#[AsCommand(name: 'app:sessions:backfill-energy', description: 'Fill charging_session.energy_wh for completed sessions that have none (data migration)')]
final class BackfillEnergyCommand extends Command
{
    public function __construct(private readonly EnergyBackfill $backfill)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows per UPDATE (1-10000)', '1000')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count the rows that still need the value');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $remaining = $this->backfill->remaining();
        if ($input->getOption('dry-run')) {
            $io->success(sprintf('%d completed session(s) still have no energy_wh.', $remaining));
            $this->warnAboutUnfillable($io);

            return Command::SUCCESS;
        }

        $batchSize = $input->getOption('batch-size');
        if (!\is_string($batchSize) || !ctype_digit($batchSize)) {
            $io->error('--batch-size must be a whole number between 1 and 10000.');

            return Command::INVALID;
        }

        try {
            $updated = $this->backfill->run((int) $batchSize);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $io->success(sprintf('%d session(s) updated, %d remaining.', $updated, $this->backfill->remaining()));

        return $this->warnAboutUnfillable($io) ? Command::FAILURE : Command::SUCCESS;
    }

    /** Completed sessions without a stop meter cannot be filled; the contract step would fail on them. */
    private function warnAboutUnfillable(SymfonyStyle $io): bool
    {
        $unfillable = $this->backfill->unfillable();
        if ($unfillable > 0) {
            $io->warning(sprintf('%d completed session(s) have no stop meter and cannot be filled: fix them by hand before the contract step.', $unfillable));
        }

        return $unfillable > 0;
    }
}
