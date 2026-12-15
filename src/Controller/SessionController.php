<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ChargingSession;
use App\Enum\SessionStatus;
use App\Monitoring\SessionMonitoring;
use App\Monitoring\TelemetryUnavailableException;
use App\Repository\ChargingSessionRepository;
use App\Repository\InvoiceRepository;
use App\Repository\PaymentRepository;
use App\Service\ConflictException;
use App\Service\SessionService;
use App\Service\StationNotFoundException;
use App\Web\SessionListInput;
use AsyncAws\Core\Exception\Exception as AwsException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Minimal web interface for charging sessions: list, details, start (from the station page) and stop.
 * The rules are in SessionService; this controller only reads the form values and shows messages.
 */
final class SessionController extends AbstractController
{
    #[Route('/sessions', name: 'app_session_index', methods: ['GET'])]
    public function index(Request $request, ChargingSessionRepository $sessions): Response
    {
        // Forgiving: a bad value in the URL is ignored or clamped, never an error page (the REST API is the strict one).
        $input = SessionListInput::fromQuery($request->query->all());

        // Count first: the number of pages is needed to clamp a page that is too far (?page=999) to the last one.
        $meta = $input->meta($sessions->countMatching($input->toQuery(1)));

        return $this->render('session/index.html.twig', [
            // Two queries for the page (ids first, then rows with their station, no N+1); none when there is nothing to show.
            'sessions' => $meta->total > 0 ? $sessions->search($input->toQuery($meta->page)) : [],
            'meta' => $meta,
            'filters' => $input->filters(),
            'onlyStale' => $input->onlyStale,
            'input' => $input,
            'statuses' => SessionStatus::cases(),
        ]);
    }

    #[Route('/sessions/{id<\d+>}', name: 'app_session_show', methods: ['GET'])]
    public function show(ChargingSession $session, PaymentRepository $payments, InvoiceRepository $invoices, SessionMonitoring $monitoring, LoggerInterface $logger): Response
    {
        $payment = $payments->findForSession($session);
        try {
            $monitor = $monitoring->forSession($session);
        } catch (TelemetryUnavailableException) {
            $monitor = null; // the page still works: the session itself comes from MySQL
        } catch (AwsException $e) {
            // Not transient (e.g. a missing table): a misconfiguration to fix, but the session page must not break.
            $logger->error('Telemetry read failed for the session page.', ['exception' => $e]);
            $monitor = null;
        }

        return $this->render('session/show.html.twig', [
            'session' => $session,
            'payment' => $payment,
            'invoice' => null === $payment ? null : $invoices->findForPayment($payment),
            'monitor' => $monitor,
        ]);
    }

    #[Route('/stations/{id<\d{1,18}>}/sessions', name: 'app_session_start', methods: ['POST'])]
    public function start(int $id, Request $request, SessionService $sessions): Response
    {
        if (!$this->isCsrfTokenValid('start-session-'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'The security token is invalid, no session was started. Please try again.');

            return $this->redirectToRoute('app_station_show', ['id' => $id]);
        }

        $meter = $this->meterReading($request, 'meterStartWh');
        if (null === $meter) {
            return $this->redirectToRoute('app_station_show', ['id' => $id]);
        }

        try {
            $session = $sessions->start($id, $meter);
        } catch (StationNotFoundException) {
            throw $this->createNotFoundException();
        } catch (ValidationFailedException|ConflictException $e) {
            $this->addFlash('error', $this->message($e));

            return $this->redirectToRoute('app_station_show', ['id' => $id]);
        }

        $this->addFlash('success', 'The charging session was started.');

        return $this->redirectToRoute('app_session_show', ['id' => $session->getId()]);
    }

    #[Route('/sessions/{id<\d+>}/stop', name: 'app_session_stop', methods: ['POST'])]
    public function stop(ChargingSession $session, Request $request, SessionService $sessions): Response
    {
        $target = $this->redirectToRoute('app_session_show', ['id' => $session->getId()]);

        if (!$this->isCsrfTokenValid('stop-session-'.$session->getId(), $request->request->getString('_token'))) {
            $this->addFlash('error', 'The security token is invalid, the session was not stopped. Please try again.');

            return $target;
        }

        $meter = $this->meterReading($request, 'meterStopWh');
        if (null === $meter) {
            return $target;
        }

        try {
            $sessions->stop($session, $meter);
        } catch (ValidationFailedException|ConflictException $e) {
            $this->addFlash('error', $this->message($e));

            return $target;
        }

        $this->addFlash('success', 'The charging session was stopped.');

        return $target;
    }

    /** Reads a whole number from the form; adds a flash message and returns null if it is not one. */
    private function meterReading(Request $request, string $field): ?int
    {
        $value = filter_var(trim($request->request->getString($field)), \FILTER_VALIDATE_INT);

        if (false === $value) {
            $this->addFlash('error', 'The meter reading must be a whole number of Wh.');

            return null;
        }

        return $value;
    }

    private function message(\Throwable $e): string
    {
        if ($e instanceof ValidationFailedException) {
            return (string) $e->getViolations()->get(0)->getMessage();
        }

        return $e->getMessage();
    }
}
