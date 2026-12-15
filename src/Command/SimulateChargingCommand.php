<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ChargingSession;
use App\Messaging\EventId;
use App\Monitoring\SessionReadings;
use App\Repository\ChargingSessionRepository;
use AsyncAws\Core\Exception\Exception as AwsException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Charger simulator (Task 022): behaves like the chargers of the active sessions. It signs in as the charge point
 * gateway and posts a meter value per session every --interval seconds over HTTP, exactly as a real gateway would
 * (POST /api/v1/sessions/{id}/meter-values). The readings then go through RabbitMQ to DynamoDB and appear on the
 * Live pages. Synthetic data for development and demos; it never touches billing.
 *
 * Power profile: the station's maximum power, at most 50 kW. Stations above 22 kW behave like DC chargers and
 * taper to 30 % over the last 20 % of the duration (as a battery nears full). The meter continues from the session's
 * latest reading, so a second run never makes it go backwards. A run lasts at most one hour, the lifetime of the
 * API token it signs in with.
 */
#[AsCommand(name: 'app:sim:charge', description: 'Simulate chargers: post meter values of active sessions to the API (synthetic)')]
final class SimulateChargingCommand extends Command
{
    private const float MAX_SIMULATED_KW = 50.0;
    private const float DC_ABOVE_KW = 22.0;
    private const int MAX_DURATION_SECONDS = 3600; // the API token lifetime (config/services.yaml)

    public function __construct(
        private readonly ChargingSessionRepository $sessions,
        private readonly SessionReadings $readings,
        private readonly HttpClientInterface $httpClient,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('session', null, InputOption::VALUE_REQUIRED, 'Only this session id (default: every active session)')
            ->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Seconds between readings (1-300)', '5')
            ->addOption('duration', null, InputOption::VALUE_REQUIRED, 'Seconds to run (at least one interval, at most 3600: the token lifetime)', '300')
            ->addOption('base-url', null, InputOption::VALUE_REQUIRED, 'Where the API is reached (inside Docker: the nginx service)', 'http://nginx')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Charge point gateway account (app:dev-users:create)', 'gateway@example.test')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Its password (synthetic development password)', 'gateway-dev-password');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $interval = filter_var($input->getOption('interval'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
        $duration = filter_var($input->getOption('duration'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_DURATION_SECONDS]]);
        if (false === $interval || false === $duration || $duration < $interval) {
            $io->error('--interval must be 1-300 and --duration at least one interval (at most 3600, the token lifetime).');

            return Command::INVALID;
        }

        $sessions = $this->sessionsToSimulate($input->getOption('session'));
        if ([] === $sessions) {
            $io->error('No active charging session to simulate. Start one first (web UI or POST /api/v1/stations/{id}/sessions).');

            return Command::FAILURE;
        }

        $baseUrl = rtrim((string) $input->getOption('base-url'), '/');
        try {
            $token = $this->signIn($baseUrl, (string) $input->getOption('email'), (string) $input->getOption('password'));
        } catch (\RuntimeException|TransportExceptionInterface $e) {
            $io->error('Sign-in failed: '.$e->getMessage());

            return Command::FAILURE;
        }

        /** @var array<int, array{session: ChargingSession, kw: float, dc: bool, meter: float}> $state */
        $state = [];
        foreach ($sessions as $session) {
            $kw = min($session->getStation()->getMaxPowerKw(), self::MAX_SIMULATED_KW);
            $state[(int) $session->getId()] = ['session' => $session, 'kw' => $kw, 'dc' => $session->getStation()->getMaxPowerKw() > self::DC_ABOVE_KW, 'meter' => (float) $this->startMeter($io, $session)];
            $io->writeln(sprintf('Session %d at %s: %.1f kW%s', $session->getId(), $session->getStation()->getName(), $kw, $state[(int) $session->getId()]['dc'] ? ' (DC, tapering at the end)' : ''));
        }

        $steps = intdiv($duration, $interval);
        for ($step = 1; $step <= $steps && [] !== $state; ++$step) {
            $this->clock->sleep($interval);
            $progress = $step / $steps;
            foreach ($state as $id => $charger) {
                $kw = $charger['kw'] * ($charger['dc'] && $progress > 0.8 ? 1 - ($progress - 0.8) / 0.2 * 0.7 : 1.0);
                $state[$id]['meter'] = $charger['meter'] + $kw * $interval / 3.6; // kW × s / 3600 × 1000 = Wh
                if (!$this->post($io, $baseUrl, $token, $id, (int) floor($state[$id]['meter']))) {
                    unset($state[$id]);
                }
            }
        }

        $io->success('Simulation finished.');

        return Command::SUCCESS;
    }

    /** The session's latest reading if it has one (a second run continues from there), else its start value. */
    private function startMeter(SymfonyStyle $io, ChargingSession $session): int
    {
        try {
            $latest = $this->readings->forSession((int) $session->getStation()->getId(), (int) $session->getId(), $session->getStartedAt(), $this->clock->now(), 1);
        } catch (AwsException $e) {
            $io->warning(sprintf('Session %d: latest reading unknown (%s), starting from the start value.', $session->getId(), $e->getMessage()));

            return $session->getMeterStartWh();
        }

        return max($session->getMeterStartWh(), $latest[0]['meterWh'] ?? 0);
    }

    /** @return list<ChargingSession> */
    private function sessionsToSimulate(mixed $sessionId): array
    {
        $active = $this->sessions->activeWithStations();
        if (null === $sessionId) {
            return $active;
        }

        return array_values(array_filter($active, static fn (ChargingSession $s): bool => (string) $s->getId() === (string) $sessionId));
    }

    private function signIn(string $baseUrl, string $email, string $password): string
    {
        $response = $this->httpClient->request('POST', $baseUrl.'/api/v1/auth/token', ['json' => ['email' => $email, 'password' => $password]]);
        if (201 !== $response->getStatusCode() && 200 !== $response->getStatusCode()) {
            throw new \RuntimeException(sprintf('HTTP %d. Run app:dev-users:create to create the gateway account.', $response->getStatusCode()));
        }
        $token = $response->toArray()['token'] ?? null;
        if (!\is_string($token)) {
            throw new \RuntimeException('The response has no token.');
        }

        return $token;
    }

    /** Returns false when this session must not be reported any more (stopped, or refused for good). */
    private function post(SymfonyStyle $io, string $baseUrl, string $token, int $sessionId, int $meterWh): bool
    {
        try {
            $response = $this->httpClient->request('POST', sprintf('%s/api/v1/sessions/%d/meter-values', $baseUrl, $sessionId), [
                'auth_bearer' => $token,
                'json' => ['readingId' => EventId::generate(), 'meterWh' => $meterWh, 'measuredAt' => $this->clock->now()->format(\DATE_ATOM)],
            ]);
            $status = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            $io->writeln(sprintf('Session %d: %d Wh, not sent (%s)', $sessionId, $meterWh, $e->getMessage()));

            return true;
        }

        return match (true) {
            202 === $status => $this->line($io, sprintf('Session %d: %d Wh, accepted', $sessionId, $meterWh), true),
            409 === $status => $this->line($io, sprintf('Session %d: not active any more (409), no further readings', $sessionId), false),
            429 === $status => $this->line($io, sprintf('Session %d: %d Wh, rate limited (429), retry after %s s', $sessionId, $meterWh, $response->getHeaders(false)['retry-after'][0] ?? '?'), true),
            $status >= 500 => $this->line($io, sprintf('Session %d: %d Wh, server unavailable (%d), continuing', $sessionId, $meterWh, $status), true),
            default => $this->line($io, sprintf('Session %d: refused (%d): %s', $sessionId, $status, $response->getContent(false)), false),
        };
    }

    private function line(SymfonyStyle $io, string $message, bool $continue): bool
    {
        $io->writeln($message);

        return $continue;
    }
}
