<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ChargingSession;
use App\Monitoring\SessionMonitoring;
use App\Monitoring\TelemetryUnavailableException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Live monitoring in the web interface (Task 022): the overview of active sessions and the JSON the pages poll every
 * 5 seconds (Stimulus controllers live_sessions and session_monitor). Read-only, for every signed-in person.
 */
#[IsGranted('ROLE_VIEWER')]
final class LiveSessionController extends AbstractController
{
    public function __construct(private readonly SessionMonitoring $monitoring)
    {
    }

    #[Route('/sessions/live', name: 'app_session_live', methods: ['GET'])]
    public function overview(): Response
    {
        return $this->render('session/live.html.twig', ['overview' => $this->monitoring->activeOverview()]);
    }

    /** 200 also when the telemetry store is unavailable: the sessions come from MySQL, telemetryAvailable says the rest. */
    #[Route('/sessions/live.json', name: 'app_session_live_json', methods: ['GET'])]
    public function overviewJson(): JsonResponse
    {
        return $this->json($this->monitoring->activeOverview());
    }

    #[Route('/sessions/{id<\d+>}/monitoring.json', name: 'app_session_monitoring_json', methods: ['GET'])]
    public function sessionJson(ChargingSession $session): JsonResponse
    {
        try {
            return $this->json($this->monitoring->forSession($session));
        } catch (TelemetryUnavailableException) {
            return $this->json(['error' => 'Telemetry unavailable'], Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '30']);
        }
    }
}
