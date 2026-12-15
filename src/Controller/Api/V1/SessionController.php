<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Api\ApiProblem;
use App\Api\PageMeta;
use App\Api\PaymentView;
use App\Api\SessionListQuery;
use App\Api\SessionPage;
use App\Api\SessionView;
use App\Api\StartSessionInput;
use App\Api\StopSessionInput;
use App\Entity\ChargingSession;
use App\Monitoring\SessionMonitor;
use App\Monitoring\SessionMonitoring;
use App\Monitoring\TelemetryUnavailableException;
use App\Repository\ChargingSessionRepository;
use App\Repository\InvoiceRepository;
use App\Repository\PaymentRepository;
use App\Service\SessionService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * REST API (version 1) for charging sessions.
 *
 * Unlike the station controller, this one has no #[Route] attributes: its routes are declared in
 * config/routes/api_sessions.yaml. The OpenAPI attributes below still describe each operation.
 */
#[OA\Tag(name: 'Sessions')]
#[OA\Response(response: 'default', description: 'Error. Problem details, content type application/problem+json.', content: new Model(type: ApiProblem::class))]
final class SessionController extends AbstractController
{
    private const STRICT_BODY = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

    public function __construct(
        private readonly ChargingSessionRepository $repository,
        private readonly SessionService $sessions,
        private readonly PaymentRepository $payments,
        private readonly InvoiceRepository $invoices,
    ) {
    }

    #[OA\Get(summary: 'List sessions', description: 'Paginated list of charging sessions, newest first.')]
    #[OA\Response(response: 200, description: 'One page of sessions.', content: new Model(type: SessionPage::class))]
    public function list(#[MapQueryString] SessionListQuery $query = new SessionListQuery()): JsonResponse
    {
        $total = $this->repository->countMatching($query);
        $items = array_map(SessionView::fromEntity(...), $this->repository->search($query));

        return $this->json(new SessionPage($items, new PageMeta($query->page, $query->limit, $total, (int) ceil($total / $query->limit))));
    }

    #[OA\Get(summary: 'Live monitoring of a session', description: 'Energy so far, approximate power, last reading, chart series and the newest 50 readings, from the telemetry store. Informational: billing uses the stop reading. For a completed session, comparison shows the stop reading against the last reading; a difference is expected (the last reading is taken before the stop). 503 if the telemetry store is unavailable.')]
    #[OA\Response(response: 200, description: 'The monitoring view.', content: new Model(type: SessionMonitor::class))]
    public function monitoring(ChargingSession $session, SessionMonitoring $monitoring): JsonResponse
    {
        try {
            return $this->json($monitoring->forSession($session));
        } catch (TelemetryUnavailableException $e) {
            throw new ServiceUnavailableHttpException(30, $e->getMessage(), $e);
        }
    }

    #[OA\Get(summary: 'Get one session')]
    #[OA\Response(response: 200, description: 'The session.', content: new Model(type: SessionView::class))]
    public function show(ChargingSession $session): JsonResponse
    {
        return $this->json(SessionView::fromEntity($session));
    }

    #[OA\Get(summary: 'Get the payment of a session', description: 'The payment is created when the session is stopped and processed asynchronously by the worker: poll this endpoint until the status is no longer pending. 404 while the session is active or when it cost nothing.')]
    #[OA\Response(response: 200, description: 'The payment, with its invoice once paid.', content: new Model(type: PaymentView::class))]
    public function payment(ChargingSession $session): JsonResponse
    {
        $payment = $this->payments->findForSession($session) ?? throw $this->createNotFoundException();

        return $this->json(PaymentView::fromEntity($payment, $this->invoices->findForPayment($payment)));
    }

    #[OA\Post(summary: 'Start a session on a station', description: 'The station must be active and must not have an active session (409 otherwise). The current tariff is copied onto the session.')]
    #[OA\RequestBody(required: true, content: new Model(type: StartSessionInput::class))]
    #[OA\Response(response: 201, description: 'The new active session. The Location header points to it.', content: new Model(type: SessionView::class))]
    public function start(int $id, #[MapRequestPayload(acceptFormat: 'json', serializationContext: self::STRICT_BODY)] StartSessionInput $input): JsonResponse
    {
        $session = $this->sessions->start($id, $input->meterStartWh);

        return $this->json(
            SessionView::fromEntity($session),
            Response::HTTP_CREATED,
            ['Location' => $this->generateUrl('api_v1_session_show', ['id' => $session->getId()])],
        );
    }

    #[OA\Post(summary: 'Stop a session', description: 'Computes the energy and the cost. 409 if the session is already completed or was changed concurrently.')]
    #[OA\RequestBody(required: true, content: new Model(type: StopSessionInput::class))]
    #[OA\Response(response: 200, description: 'The completed session.', content: new Model(type: SessionView::class))]
    public function stop(ChargingSession $session, #[MapRequestPayload(acceptFormat: 'json', serializationContext: self::STRICT_BODY)] StopSessionInput $input): JsonResponse
    {
        $this->sessions->stop($session, $input->meterStopWh);

        return $this->json(SessionView::fromEntity($session));
    }
}
