<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Repository\ChargingStationRepository;
use App\Service\SessionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Load generator for the RabbitMQ lab (Task 018): starts and stops N charging sessions through the real
 * SessionService, so every stop writes the session, the payment and the SessionCompleted outbox row in one
 * transaction, exactly like the API. Synthetic data only; registered in dev and test only.
 *
 *   php bin/console app:sim:sessions --count=20
 *   php bin/console app:sim:sessions --count=1 --serial=ST-NOTIFY-FLAKY-1     (failure simulations by serial)
 */
#[When(env: 'dev')]
#[When(env: 'test')]
#[AsCommand(name: 'app:sim:sessions', description: 'Start and stop N synthetic charging sessions (outbox and RabbitMQ load generator)')]
final class SimulateSessionsCommand extends Command
{
    private const int MAX_COUNT = 100_000;

    public function __construct(
        private readonly SessionService $sessions,
        private readonly ChargingStationRepository $stations,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('count', null, InputOption::VALUE_REQUIRED, 'Sessions to start and stop (1-100000)', '10')
            ->addOption('serial', null, InputOption::VALUE_REQUIRED, 'Station serial number (created if it does not exist)', 'SIM-LOAD-1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $count = $input->getOption('count');
        $serial = $input->getOption('serial');
        if (!\is_string($count) || !ctype_digit($count) || (int) $count < 1 || (int) $count > self::MAX_COUNT) {
            $io->error(sprintf('--count must be a whole number between 1 and %d.', self::MAX_COUNT));

            return Command::INVALID;
        }
        if (!\is_string($serial) || 1 !== preg_match('/^[A-Za-z0-9-]{3,50}$/', $serial)) {
            $io->error('--serial must be 3-50 letters, digits or dashes.');

            return Command::INVALID;
        }

        $stationId = $this->stationId($serial);
        $started = microtime(true);
        for ($i = 1; $i <= (int) $count; ++$i) {
            $session = $this->sessions->start($stationId, 100_000);
            // 1.0 to 30.0 kWh, deterministic per iteration.
            $this->sessions->stop($session, 100_000 + 1_000 * (1 + $i % 30));
            if (0 === $i % 200) {
                $this->entityManager->clear(); // keep memory flat on long runs
            }
        }
        $seconds = microtime(true) - $started;

        $io->success(sprintf(
            '%d session(s) completed at station %s in %.2f s (%.1f stops/s). Each wrote one SessionCompleted row to the outbox.',
            (int) $count,
            $serial,
            $seconds,
            (int) $count / max($seconds, 0.001),
        ));

        return Command::SUCCESS;
    }

    private function stationId(string $serial): int
    {
        $station = $this->stations->findOneBy(['serialNumber' => $serial]);
        if (null === $station) {
            $station = new ChargingStation('Simulated '.$serial, $serial, '1 Simulation Street', 22.0, StationStatus::Active);
            $this->entityManager->persist($station);
            $this->entityManager->flush();
        }

        return (int) $station->getId();
    }
}
