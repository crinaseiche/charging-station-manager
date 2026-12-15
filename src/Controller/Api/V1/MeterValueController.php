<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Api\ApiProblem;
use App\Api\MeterValueInput;
use App\Entity\ChargingSession;
use App\Telemetry\MeterValueIngestion;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * Chargers report meter readings of an active session (Task 022). Only the charge point gateway role may call it.
 * The rules are in MeterValueIngestion; the reading is processed asynchronously (RabbitMQ, then DynamoDB).
 */
#[OA\Tag(name: 'Telemetry')]
#[OA\Response(response: 'default', description: 'Error. Problem details, content type application/problem+json.', content: new Model(type: ApiProblem::class))]
final class MeterValueController extends AbstractController
{
    private const STRICT_BODY = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

    #[Route('/api/v1/sessions/{id<\d+>}/meter-values', name: 'api_v1_session_meter_values', methods: ['POST'])]
    #[OA\Post(summary: 'Report a meter reading of an active session', description: 'For charge points (role ROLE_CHARGE_POINT). 202: accepted and queued; it appears in the monitoring a moment later. 409 if the session is not active, 422 if the reading is implausible, 429 if the station reports too often (Retry-After), 503 if readings cannot be queued.')]
    #[OA\RequestBody(required: true, content: new Model(type: MeterValueInput::class))]
    #[OA\Response(response: 202, description: 'Accepted for processing.')]
    public function report(
        ChargingSession $session,
        #[MapRequestPayload(acceptFormat: 'json', serializationContext: self::STRICT_BODY)] MeterValueInput $input,
        MeterValueIngestion $ingestion,
    ): Response {
        $ingestion->accept($session, $input);

        return new Response(null, Response::HTTP_ACCEPTED);
    }
}
