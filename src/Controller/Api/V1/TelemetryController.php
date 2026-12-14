<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Api\ApiProblem;
use App\Api\ReadingListQuery;
use App\Api\ReadingPageView;
use App\Entity\ChargingStation;
use App\Telemetry\DynamoDb\InvalidCursorException;
use App\Telemetry\DynamoDb\TelemetryReadings;
use AsyncAws\Core\Exception\Exception as AwsException;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Meter readings of a station, read from DynamoDB (Task 020). The station itself comes from MySQL (404 if unknown);
 * its readings come from the telemetry table, so this is the one place the API reads two stores.
 */
#[Route('/api/v1/stations/{id<\d+>}/readings')]
#[OA\Tag(name: 'Telemetry')]
#[OA\Response(response: 'default', description: 'Error. Problem details, content type application/problem+json.', content: new Model(type: ApiProblem::class))]
final class TelemetryController extends AbstractController
{
    public function __construct(
        private readonly TelemetryReadings $readings,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'api_v1_station_readings', methods: ['GET'])]
    #[OA\Get(summary: 'List readings of a station', description: 'Newest first, cursor-paginated. 400 for a cursor not issued for this station and range; 503 if the telemetry store is unavailable.')]
    #[OA\Response(response: 200, description: 'One page of readings.', content: new Model(type: ReadingPageView::class))]
    public function list(ChargingStation $station, #[MapQueryString] ReadingListQuery $query = new ReadingListQuery()): JsonResponse
    {
        $now = $this->clock->now();
        try {
            $page = $this->readings->page((int) $station->getId(), $query->fromTime($now), $query->toTime($now), $query->limit, $query->cursor);
        } catch (InvalidCursorException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        } catch (AwsException $e) {
            throw $this->unavailable($e);
        }

        return $this->json(new ReadingPageView($page->items, $page->nextCursor));
    }

    #[Route('/latest', name: 'api_v1_station_reading_latest', methods: ['GET'])]
    #[OA\Get(summary: 'Latest reading of a station', description: 'consistent=true: strongly consistent read (sees every acknowledged write); false (default): eventually consistent, half the read cost on AWS.')]
    #[OA\Response(response: 200, description: 'The latest reading and how many readings moved it forward.')]
    public function latest(ChargingStation $station, #[MapQueryParameter] bool $consistent = false): JsonResponse
    {
        try {
            $latest = $this->readings->latest((int) $station->getId(), $consistent);
        } catch (AwsException $e) {
            throw $this->unavailable($e);
        }
        if (null === $latest) {
            throw new NotFoundHttpException('No reading for this station yet.');
        }

        return $this->json($latest + ['consistentRead' => $consistent]);
    }

    private function unavailable(AwsException $e): ServiceUnavailableHttpException
    {
        return new ServiceUnavailableHttpException(30, 'The telemetry store is unavailable. Try again later.', $e);
    }
}
