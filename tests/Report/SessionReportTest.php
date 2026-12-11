<?php

declare(strict_types=1);

namespace App\Tests\Report;

use App\Api\SessionReportQuery;
use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Entity\Payment;
use App\Enum\PaymentStatus;
use App\Enum\ReportGroupBy;
use App\Enum\StationStatus;
use App\Report\SessionReportService;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The reporting read model against the MySQL test database: aggregates, boundaries, money rules, validation.
 */
final class SessionReportTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CleansDatabase;

    private EntityManagerInterface $entityManager;
    private SessionReportService $reports;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->reports = self::getContainer()->get(SessionReportService::class);
        $this->cleanDatabase($this->entityManager->getConnection());
    }

    private function station(string $name, string $serial): ChargingStation
    {
        $station = new ChargingStation($name, $serial, '1 Example Street', 22.5, StationStatus::Active);
        $this->entityManager->persist($station);
        $this->entityManager->flush();

        return $station;
    }

    /**
     * A completed session on $endedAt with the given energy; 35 cents per kWh. $paid: succeeded payment, pending payment or none.
     */
    private function completedSession(ChargingStation $station, string $endedAt, int $energyWh, ?PaymentStatus $paid = PaymentStatus::Succeeded, string $currency = 'EUR'): ChargingSession
    {
        $end = new \DateTimeImmutable($endedAt, new \DateTimeZone('UTC'));
        $session = new ChargingSession($station, 1000, 35, $currency, $end->modify('-1 hour'));
        $cost = intdiv(2 * $energyWh * 35 + 1000, 2000);
        $session->complete(1000 + $energyWh, $cost, $end);
        $this->entityManager->persist($session);
        $this->entityManager->flush();

        if (null !== $paid) {
            $payment = new Payment($session, $cost, $currency, $end);
            if (PaymentStatus::Succeeded === $paid) {
                $payment->markSucceeded('SIM-TEST', $end);
            }
            $this->entityManager->persist($payment);
            $this->entityManager->flush();
        }

        return $session;
    }

    private function query(string $from, string $to, ReportGroupBy $groupBy = ReportGroupBy::Station): SessionReportQuery
    {
        return new SessionReportQuery($from, $to, $groupBy);
    }

    public function testStationReportSumsSessionsEnergyBilledAndPaid(): void
    {
        $alpha = $this->station('Alpha', 'SN-A');
        $beta = $this->station('Beta', 'SN-B');
        $this->completedSession($alpha, '2026-11-10 10:00:00', 10_000);          // 350 cents, paid
        $this->completedSession($alpha, '2026-11-11 11:00:00', 20_000, PaymentStatus::Pending); // 700 cents, not paid yet
        $this->completedSession($beta, '2026-11-12 09:00:00', 5_000);            // 175 cents, paid

        $report = $this->reports->reportFor($this->query('2026-11-01', '2026-11-30'));

        self::assertSame('2026-11-01', $report->from);
        self::assertSame('EUR', $report->currency);
        self::assertCount(2, $report->rows);
        // Ordered by what was paid (descending): Alpha 350, Beta 175.
        [$first, $second] = $report->rows;
        self::assertSame('Alpha', $first->label);
        self::assertSame([2, 30_000, 1050, 350], [$first->sessions, $first->energyWh, $first->billedCents, $first->paidCents]);
        self::assertSame('Beta', $second->label);
        self::assertSame([1, 5_000, 175, 175], [$second->sessions, $second->energyWh, $second->billedCents, $second->paidCents]);
        self::assertSame([3, 35_000, 1225, 525], [$report->totals->sessions, $report->totals->energyWh, $report->totals->billedCents, $report->totals->paidCents]);
    }

    public function testDayReportGroupsByTheDayTheSessionEnded(): void
    {
        $station = $this->station('Alpha', 'SN-A');
        $this->completedSession($station, '2026-11-10 00:00:00', 1_000);
        $this->completedSession($station, '2026-11-10 23:59:59', 2_000);
        $this->completedSession($station, '2026-11-12 12:00:00', 4_000);

        $report = $this->reports->reportFor($this->query('2026-11-01', '2026-11-30', ReportGroupBy::Day));

        self::assertSame(['2026-11-10', '2026-11-12'], array_map(static fn ($r): string => $r->key, $report->rows));
        self::assertSame([2, 3_000], [$report->rows[0]->sessions, $report->rows[0]->energyWh]);
        self::assertSame([1, 4_000], [$report->rows[1]->sessions, $report->rows[1]->energyWh]);
    }

    public function testTheStoredEnergyIsReportedNotTheMeterDifference(): void
    {
        $station = $this->station('Alpha', 'SN-A');
        $this->storeEnergy($this->completedSession($station, '2026-11-10 10:00:00', 5_000), 4_200);
        // A stored 0 is a value, not "missing": it must not fall back to the meters (1,000 Wh here).
        $this->storeEnergy($this->completedSession($station, '2026-11-11 10:00:00', 1_000), 0);

        $byStation = $this->reports->reportFor($this->query('2026-11-01', '2026-11-30'));
        $byDay = $this->reports->reportFor($this->query('2026-11-01', '2026-11-30', ReportGroupBy::Day));

        self::assertSame(4_200, $byStation->rows[0]->energyWh);
        self::assertSame(4_200, $byStation->totals->energyWh);
        self::assertSame([4_200, 0], [$byDay->rows[0]->energyWh, $byDay->rows[1]->energyWh]);
    }

    public function testASessionWithoutStoredEnergyFallsBackToTheMeters(): void
    {
        $station = $this->station('Alpha', 'SN-A');
        // Completed before energy_wh existed and not backfilled yet: the meters still give the right answer.
        $this->storeEnergy($this->completedSession($station, '2026-11-10 09:00:00', 3_000), null);
        $this->completedSession($station, '2026-11-10 10:00:00', 2_000); // stored 2,000 by complete()

        $byStation = $this->reports->reportFor($this->query('2026-11-01', '2026-11-30'));
        $byDay = $this->reports->reportFor($this->query('2026-11-01', '2026-11-30', ReportGroupBy::Day));

        self::assertSame(5_000, $byStation->rows[0]->energyWh);
        self::assertSame(5_000, $byStation->totals->energyWh);
        self::assertSame(5_000, $byDay->rows[0]->energyWh);
    }

    /** Overwrites the stored energy directly in the table (a value that differs from the meters, or NULL = not backfilled). */
    private function storeEnergy(ChargingSession $session, ?int $energyWh): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE charging_session SET energy_wh = :energy WHERE id = :id',
            ['energy' => $energyWh, 'id' => $session->getId()],
        );
    }

    public function testBothEndsOfThePeriodAreIncludedAndOutsideSessionsAreNot(): void
    {
        $station = $this->station('Alpha', 'SN-A');
        $this->completedSession($station, '2026-10-31 23:59:59', 1_000); // before
        $this->completedSession($station, '2026-11-01 00:00:00', 1_000); // first second of the first day
        $this->completedSession($station, '2026-11-30 23:59:59', 1_000); // last second of the last day
        $this->completedSession($station, '2026-12-01 00:00:00', 1_000); // after

        $report = $this->reports->reportFor($this->query('2026-11-01', '2026-11-30'));

        self::assertSame(2, $report->totals->sessions);
    }

    public function testActiveSessionsAndOtherCurrenciesAreNotCounted(): void
    {
        $station = $this->station('Alpha', 'SN-A');
        $this->completedSession($station, '2026-11-10 10:00:00', 1_000);
        $this->completedSession($station, '2026-11-10 10:00:00', 1_000, currency: 'USD');
        $active = new ChargingSession($station, 0, 35, 'EUR', new \DateTimeImmutable('2026-11-10 08:00:00'));
        $this->entityManager->persist($active);
        $this->entityManager->flush();

        $report = $this->reports->reportFor($this->query('2026-11-01', '2026-11-30'));

        self::assertSame(1, $report->totals->sessions, 'only completed sessions in the tariff currency are summed');
    }

    public function testAnEmptyPeriodGivesZerosNotAnError(): void
    {
        $report = $this->reports->reportFor($this->query('2026-11-01', '2026-11-30'));

        self::assertSame([], $report->rows);
        self::assertSame([0, 0, 0, 0], [$report->totals->sessions, $report->totals->energyWh, $report->totals->billedCents, $report->totals->paidCents]);
    }

    public function testTheDefaultPeriodIsTheLastThirtyDaysEndingToday(): void
    {
        self::mockTime('2026-11-30 23:59:59 UTC'); // a fixed clock: no dependence on the real time of day

        $report = $this->reports->reportFor(new SessionReportQuery());

        self::assertSame('2026-11-30', $report->to);
        self::assertSame('2026-11-01', $report->from);
    }

    public function testEmptyDatesMeanNotGiven(): void
    {
        self::mockTime('2026-11-30 10:00:00 UTC');

        $report = $this->reports->reportFor(new SessionReportQuery('', ''));

        self::assertSame(['2026-11-01', '2026-11-30'], [$report->from, $report->to]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedDays(): iterable
    {
        yield 'text' => ['foo'];
        yield 'relative date' => ['+1 year'];
        yield 'date with extra text' => ['2026-01-01 +400 days'];
        yield 'impossible day' => ['2026-02-30'];
        yield 'wrong order of parts' => ['30-11-2026'];
    }

    #[DataProvider('malformedDays')]
    public function testOnlyRealCalendarDaysAreAccepted(string $day): void
    {
        $this->expectException(ValidationFailedException::class);

        $this->reports->reportFor(new SessionReportQuery($day, '2026-11-30'));
    }

    public function testTheTotalsCoverEveryGroupEvenWhenTheRowsAreCapped(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->completedSession($this->station('S'.$i, 'SN-'.$i), '2026-11-10 10:00:00', 1_000);
        }
        $capped = new SessionReportService($this->entityManager->getConnection(), self::getContainer()->get(\Psr\Clock\ClockInterface::class), 'EUR', 2);

        $report = $capped->reportFor($this->query('2026-11-01', '2026-11-30'));

        self::assertCount(2, $report->rows);
        self::assertTrue($report->truncated, 'the caller is told that the list was cut');
        self::assertSame(5, $report->totals->sessions, 'the totals still count all five stations');
        self::assertSame(5_000, $report->totals->energyWh);
    }

    public function testAReportWithExactlyTheCapRowsIsNotTruncated(): void
    {
        $this->completedSession($this->station('A', 'SN-A'), '2026-11-10 10:00:00', 1_000);
        $this->completedSession($this->station('B', 'SN-B'), '2026-11-10 10:00:00', 1_000);
        $exact = new SessionReportService($this->entityManager->getConnection(), self::getContainer()->get(\Psr\Clock\ClockInterface::class), 'EUR', 2);

        $report = $exact->reportFor($this->query('2026-11-01', '2026-11-30'));

        self::assertCount(2, $report->rows);
        self::assertFalse($report->truncated, 'exactly the cap is not "cut"');
    }

    public function testASmallReportIsNotMarkedTruncated(): void
    {
        $this->completedSession($this->station('Alpha', 'SN-A'), '2026-11-10 10:00:00', 1_000);

        self::assertFalse($this->reports->reportFor($this->query('2026-11-01', '2026-11-30'))->truncated);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidPeriods(): iterable
    {
        yield 'first day after the last day' => ['2026-11-30', '2026-11-01'];
        yield 'more than 366 days' => ['2025-01-01', '2026-11-30'];
    }

    #[DataProvider('invalidPeriods')]
    public function testAnInvalidPeriodIsRejected(string $from, string $to): void
    {
        $this->expectException(ValidationFailedException::class);

        $this->reports->reportFor($this->query($from, $to));
    }

    public function testExactlyOneYearIsAllowed(): void
    {
        $report = $this->reports->reportFor($this->query('2026-01-01', '2026-12-31'));

        self::assertSame([], $report->rows);
    }

    public function testTheReportNeedsTwoQueriesNoMatterHowMuchDataThereIs(): void
    {
        for ($i = 1; $i <= 12; ++$i) {
            $this->completedSession($this->station('S'.$i, 'SN-'.$i), sprintf('2026-11-%02d 10:00:00', $i), 1_000 * $i);
        }

        $before = $this->selectCount();
        $report = $this->reports->reportFor($this->query('2026-11-01', '2026-11-30'));
        $after = $this->selectCount();

        self::assertCount(12, $report->rows);
        self::assertSame(2, $after - $before, 'the rows and the totals: two aggregate queries, not one per station or per session (no N+1)');
    }

    /** MySQL's own counter of SELECT statements run on this connection. */
    private function selectCount(): int
    {
        $row = $this->entityManager->getConnection()->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_select'");
        self::assertIsArray($row);

        return (int) $row['Value'];
    }
}
