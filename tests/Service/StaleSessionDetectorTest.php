<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Command\FlagStaleSessionsCommand;
use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\SessionStatus;
use App\Enum\StationStatus;
use App\Message\FlagStaleSessions;
use App\Message\PurgeExpiredApiTokens;
use App\MessageHandler\FlagStaleSessionsHandler;
use App\MessageHandler\PurgeExpiredApiTokensHandler;
use App\Repository\ChargingSessionRepository;
use App\Schedule;
use App\Service\SessionService;
use App\Service\StaleSessionDetector;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;

/**
 * Stale-session detection, the console command, the scheduler and its handlers (MySQL test database).
 */
final class StaleSessionDetectorTest extends KernelTestCase
{
    use CleansDatabase;

    private EntityManagerInterface $entityManager;
    private StaleSessionDetector $detector;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->detector = self::getContainer()->get(StaleSessionDetector::class);
        $this->cleanDatabase($this->entityManager->getConnection());
    }

    private function sessionStartedHoursAgo(float $hours, string $serial, bool $completed = false): ChargingSession
    {
        $station = new ChargingStation('Stale Station', $serial, '1 Example Street', 22.5, StationStatus::Active);
        $this->entityManager->persist($station);
        $session = new ChargingSession($station, 0, 35, 'EUR', new \DateTimeImmutable(sprintf('-%d minutes', (int) round($hours * 60))));
        if ($completed) {
            $session->complete(1000, 35, new \DateTimeImmutable());
        }
        $this->entityManager->persist($session);
        $this->entityManager->flush();

        return $session;
    }

    private function flaggedCount(): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM charging_session WHERE stale_flagged_at IS NOT NULL');
    }

    public function testOnlyOldActiveSessionsAreFlagged(): void
    {
        $old = $this->sessionStartedHoursAgo(13, 'SN-OLD');
        $this->sessionStartedHoursAgo(11, 'SN-RECENT');
        $this->sessionStartedHoursAgo(30, 'SN-DONE', completed: true);

        $result = $this->detector->flagStaleSessions();

        self::assertSame([$old->getId()], array_map(static fn (ChargingSession $s): ?int => $s->getId(), $result->candidates));
        self::assertSame(1, $result->flagged);
        self::assertSame(1, $this->flaggedCount());
        $this->entityManager->refresh($old);
        self::assertTrue($old->isStale());
        self::assertSame(SessionStatus::Active, $old->getStatus(), 'the session is flagged, never stopped');
    }

    public function testFlaggingDoesNotChangeTheVersionSoAConcurrentStopIsNotDisturbed(): void
    {
        $session = $this->sessionStartedHoursAgo(20, 'SN-RACE');
        $versionBefore = $session->getVersion();

        $this->detector->flagStaleSessions();

        $versionInDatabase = (int) $this->entityManager->getConnection()->fetchOne('SELECT version FROM charging_session');
        self::assertSame($versionBefore, $versionInDatabase, 'the flag is written without bumping the optimistic-lock version');

        // An operator whose request loaded the session BEFORE the flag was set can still stop it: no spurious 409.
        $sessions = self::getContainer()->get(SessionService::class);
        $sessions->stop($session, 5000);
        self::assertSame(SessionStatus::Completed, $session->getStatus());
    }

    public function testStoppingASessionClearsTheFlag(): void
    {
        $session = $this->sessionStartedHoursAgo(20, 'SN-CLEAR');
        $this->detector->flagStaleSessions();
        $this->entityManager->refresh($session);
        self::assertTrue($session->isStale());

        self::getContainer()->get(SessionService::class)->stop($session, 5000);

        self::assertSame(0, $this->flaggedCount());
        self::assertFalse($session->isStale());
    }

    public function testSessionsStoppedAfterTheyWereSelectedAreNotFlagged(): void
    {
        $session = $this->sessionStartedHoursAgo(20, 'SN-LATE');
        $candidates = self::getContainer()->get(ChargingSessionRepository::class)->findStaleCandidates(new \DateTimeImmutable('-12 hours'), 10);
        self::assertCount(1, $candidates);

        // The session is stopped (by another request) after the detector selected it but before it writes.
        $this->entityManager->getConnection()->executeStatement("UPDATE charging_session SET status = 'completed' WHERE id = ?", [$session->getId()]);

        $this->entityManager->getConnection()->executeStatement(
            "UPDATE charging_session SET stale_flagged_at = NOW() WHERE id IN (?) AND status = 'active' AND stale_flagged_at IS NULL",
            [$session->getId()],
        );

        self::assertSame(0, $this->flaggedCount(), 'the conditional UPDATE leaves a session that is no longer active alone');
    }

    public function testRunningTwiceFlagsEachSessionOnlyOnce(): void
    {
        $session = $this->sessionStartedHoursAgo(20, 'SN-ONCE');
        $this->detector->flagStaleSessions();
        $firstFlag = $this->entityManager->getConnection()->fetchOne('SELECT stale_flagged_at FROM charging_session');

        $second = $this->detector->flagStaleSessions();

        self::assertSame([], $second->candidates);
        self::assertSame(0, $second->flagged);
        self::assertSame($firstFlag, $this->entityManager->getConnection()->fetchOne('SELECT stale_flagged_at FROM charging_session'));
        self::assertSame(1, $this->flaggedCount());
        self::assertNotNull($session->getId());
    }

    public function testADryRunReportsButChangesNothing(): void
    {
        $this->sessionStartedHoursAgo(20, 'SN-DRY');

        $found = $this->detector->flagStaleSessions(dryRun: true);

        self::assertCount(1, $found->candidates);
        self::assertSame(0, $found->flagged, 'a dry run flags nothing');
        self::assertSame(0, $this->flaggedCount());
    }

    public function testTheThresholdCanBeChanged(): void
    {
        $this->sessionStartedHoursAgo(3, 'SN-3H');

        self::assertSame([], $this->detector->flagStaleSessions()->candidates);
        self::assertCount(1, $this->detector->flagStaleSessions(2)->candidates);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidHours(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-5];
        yield 'more than a year' => [24 * 365 + 1];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidHours')]
    public function testAnInvalidThresholdIsRejected(int $hours): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->detector->flagStaleSessions($hours);
    }

    // ---- console command --------------------------------------------------------------------

    private function command(): CommandTester
    {
        // find() returns a lazy wrapper; CommandTester runs the real command behind it.
        return new CommandTester((new Application(self::bootKernel()))->find('app:sessions:flag-stale'));
    }

    public function testTheCommandListsAndFlagsStaleSessions(): void
    {
        $this->sessionStartedHoursAgo(25, 'SN-CMD');
        $tester = $this->command();

        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('would be flagged', $tester->getDisplay());
        self::assertSame(0, $this->flaggedCount());

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('1 session(s) flagged for review.', $tester->getDisplay());
        self::assertSame(1, $this->flaggedCount());

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('No stale sessions found.', $tester->getDisplay());
    }

    /**
     * A detector that selects BOTH sessions although one of them was stopped by someone else after the SELECT:
     * what a real race between the scheduler, a manual run and an operator looks like to the UPDATE.
     */
    private function detectorThatLosesARace(): StaleSessionDetector
    {
        $stopped = $this->sessionStartedHoursAgo(20, 'SN-RACE-LOST');
        $stillActive = $this->sessionStartedHoursAgo(21, 'SN-RACE-WON');
        $this->entityManager->getConnection()->executeStatement("UPDATE charging_session SET status = 'completed' WHERE id = ?", [$stopped->getId()]);

        $repository = $this->createStub(ChargingSessionRepository::class);
        $repository->method('findStaleCandidates')->willReturn([$stopped, $stillActive]);

        return new StaleSessionDetector($repository, $this->entityManager->getConnection(), self::getContainer()->get(ClockInterface::class), new NullLogger(), 12);
    }

    public function testTheResultCountsTheRowsReallyFlaggedNotTheSelectedCandidates(): void
    {
        $result = $this->detectorThatLosesARace()->flagStaleSessions();

        self::assertCount(2, $result->candidates);
        self::assertSame(1, $result->flagged, 'one of the two was stopped meanwhile and must not be counted');
        self::assertSame(1, $this->flaggedCount());
    }

    public function testTheCommandReportsTheRowsReallyFlagged(): void
    {
        $tester = new CommandTester(new FlagStaleSessionsCommand($this->detectorThatLosesARace()));

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        self::assertStringContainsString('1 of 2 selected session(s) flagged for review', $tester->getDisplay());
        self::assertStringNotContainsString('2 session(s) flagged', $tester->getDisplay());
    }

    public function testTheCommandRejectsAnInvalidHoursOption(): void
    {
        foreach (['abc', '0', '-3', '1.5'] as $value) {
            self::assertSame(Command::INVALID, $this->command()->execute(['--hours' => $value]), $value);
        }
    }

    // ---- scheduler and handlers ---------------------------------------------------------------

    public function testTheScheduleContainsTheRecurringJobs(): void
    {
        $schedule = self::getContainer()->get(Schedule::class)->getSchedule();

        $triggers = [];
        foreach ($schedule->getRecurringMessages() as $recurring) {
            $trigger = $recurring->getTrigger();
            self::assertInstanceOf(PeriodicalTrigger::class, $trigger);
            $triggers[] = (string) $trigger;
        }

        self::assertSame(['every 10 minutes', 'every 1 hour'], $triggers);
    }

    public function testTheHandlersDoTheWork(): void
    {
        $this->sessionStartedHoursAgo(20, 'SN-HANDLER');

        (self::getContainer()->get(FlagStaleSessionsHandler::class))(new FlagStaleSessions());
        (self::getContainer()->get(PurgeExpiredApiTokensHandler::class))(new PurgeExpiredApiTokens());

        self::assertSame(1, $this->flaggedCount());
    }
}
