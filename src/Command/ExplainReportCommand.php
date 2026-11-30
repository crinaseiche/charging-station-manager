<?php

declare(strict_types=1);

namespace App\Command;

use App\Api\SessionReportQuery;
use App\Enum\ReportGroupBy;
use App\Report\SessionReportService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Shows how MySQL executes the report queries (EXPLAIN). Read-only: it only runs EXPLAIN / EXPLAIN ANALYZE.
 *
 *   php bin/console app:report:explain                       the plans of the report queries (by station, by day, totals)
 *   php bin/console app:report:explain --analyze             also runs them and shows the real times (EXPLAIN ANALYZE)
 *   php bin/console app:report:explain --without-index       the same, but ignoring the reporting index (compare!)
 *   php bin/console app:report:explain --force-index         the same, but forcing MySQL to use the reporting index
 *
 * What to read in the plan: "type" (ref/range are good, ALL is a full table scan), "key" (the index used),
 * "rows" (estimated rows examined), "Extra" (Using temporary / Using filesort cost memory or disk).
 */
#[AsCommand(name: 'app:report:explain', description: 'Show the MySQL execution plan (EXPLAIN) of the report queries')]
final class ExplainReportCommand extends Command
{
    private const REPORT_INDEX = 'idx_charging_session_report';

    public function __construct(
        private readonly SessionReportService $reports,
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'First day (YYYY-MM-DD)')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Last day (YYYY-MM-DD)')
            ->addOption('analyze', null, InputOption::VALUE_NONE, 'Use EXPLAIN ANALYZE: executes the query and shows actual times')
            ->addOption('without-index', null, InputOption::VALUE_NONE, sprintf('Tell MySQL to ignore %s (to see the plan without it)', self::REPORT_INDEX))
            ->addOption('force-index', null, InputOption::VALUE_NONE, sprintf('Tell MySQL to use %s (to compare with its own choice)', self::REPORT_INDEX));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('without-index') && $input->getOption('force-index')) {
            $io->error('Use either --without-index or --force-index, not both.');

            return Command::INVALID;
        }

        $from = $input->getOption('from');
        $to = $input->getOption('to');
        $query = new SessionReportQuery(\is_string($from) ? $from : null, \is_string($to) ? $to : null);

        try {
            [$fromDay, $toDay] = $this->reports->period($query);
        } catch (ValidationFailedException $e) {
            $io->error((string) $e->getViolations()->get(0)->getMessage());

            return Command::INVALID;
        }

        $queries = [];
        foreach (ReportGroupBy::cases() as $groupBy) {
            $queries['grouped by '.$groupBy->value] = $this->reports->describeQuery($fromDay, $toDay, $groupBy);
        }
        $queries['totals (no grouping, no row cap)'] = $this->reports->describeTotalsQuery($fromDay, $toDay);

        foreach ($queries as $title => $described) {
            $sql = $described['sql'];
            $hint = $input->getOption('without-index') ? 'IGNORE' : ($input->getOption('force-index') ? 'FORCE' : null);
            if (null !== $hint) {
                $sql = str_replace('FROM charging_session s', sprintf('FROM charging_session s %s INDEX (%s)', $hint, self::REPORT_INDEX), $sql, $replacements);
                if (1 !== $replacements) {
                    // The builder output changed: never print a plan that pretends to have the hint.
                    $io->error('Could not add the index hint to the generated SQL.');

                    return Command::FAILURE;
                }
            }

            $io->section(sprintf('Report %s (%s to %s)%s', $title, $fromDay->format('Y-m-d'), $toDay->format('Y-m-d'), $input->getOption('without-index') ? ', ignoring the reporting index' : ($input->getOption('force-index') ? ', forcing the reporting index' : '')));
            $io->writeln('<comment>'.$sql.'</comment>');

            if ($input->getOption('analyze')) {
                $plan = $this->connection->fetchFirstColumn('EXPLAIN ANALYZE '.$sql, $described['params']);
                $io->writeln('');
                $io->writeln(implode("\n", $plan));

                continue;
            }

            $rows = $this->connection->fetchAllAssociative('EXPLAIN '.$sql, $described['params']);
            $io->table(
                ['table', 'type', 'possible_keys', 'key', 'rows', 'filtered', 'Extra'],
                array_map(static fn (array $r): array => [$r['table'], $r['type'], $r['possible_keys'] ?? '-', $r['key'] ?? '-', $r['rows'], $r['filtered'], $r['Extra'] ?? ''], $rows),
            );
        }

        return Command::SUCCESS;
    }
}
