<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Api\ActiveSessionSummary;
use App\Api\ApiProblem;
use App\Api\PageMeta;
use App\Api\StationInput;
use App\Api\StationListQuery;
use App\Api\StationPage;
use App\Api\StationView;
use App\Entity\ChargingStation;
use App\Repository\ChargingSessionRepository;
use App\Repository\ChargingStationRepository;
use App\Security\Voter\StationVoter;
use App\Service\StationService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * REST API (version 1) for charging stations.
 *
 * Request parsing and validation are done by argument resolvers (#[MapRequestPayload],
 * #[MapQueryString]), the rules live on the entity and the writes in StationService, so this
 * controller only translates between HTTP and those parts. Errors are rendered by ApiExceptionListener.
 */
#[Route('/api/v1/stations')]
#[OA\Tag(name: 'Stations')]
#[OA\Response(response: 'default', description: 'Error. Problem details, content type application/problem+json.', content: new Model(type: ApiProblem::class))]
final class StationController extends AbstractController
{
    /** A body field that is not part of the contract is rejected instead of silently ignored. */
    private const STRICT_BODY = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

    public function __construct(
        private readonly ChargingStationRepository $repository,
        private readonly ChargingSessionRepository $sessions,
        private readonly StationService $stations,
    ) {
    }

    #[Route('', name: 'api_v1_station_list', methods: ['GET'])]
    #[OA\Get(summary: 'List stations', description: 'Paginated, filterable and sortable list of charging stations.')]
    #[OA\Response(response: 200, description: 'One page of stations.', content: new Model(type: StationPage::class))]
    public function list(#[MapQueryString] StationListQuery $query = new StationListQuery()): JsonResponse
    {
        $total = $this->repository->countMatching($query);
        $items = $this->views($this->repository->search($query));

        return $this->json(new StationPage($items, new PageMeta($query->page, $query->limit, $total, (int) ceil($total / $query->limit))));
    }

    #[Route('/{id<\d+>}', name: 'api_v1_station_show', methods: ['GET'])]
    #[OA\Get(summary: 'Get one station')]
    #[OA\Response(response: 200, description: 'The station.', content: new Model(type: StationView::class))]
    public function show(ChargingStation $station): JsonResponse
    {
        return $this->json($this->view($station));
    }

    #[Route('', name: 'api_v1_station_create', methods: ['POST'])]
    #[OA\Post(summary: 'Create a station', description: 'All five fields are required. The serial number must be unique.')]
    #[OA\RequestBody(required: true, content: new Model(type: StationInput::class))]
    #[OA\Response(response: 201, description: 'The created station. The Location header points to it.', content: new Model(type: StationView::class))]
    public function create(#[MapRequestPayload(acceptFormat: 'json', serializationContext: self::STRICT_BODY)] StationInput $input): JsonResponse
    {
        $station = $this->stations->create($input);

        return $this->json(
            $this->view($station),
            Response::HTTP_CREATED,
            ['Location' => $this->generateUrl('api_v1_station_show', ['id' => $station->getId()])],
        );
    }

    #[Route('/{id<\d+>}', name: 'api_v1_station_replace', methods: ['PUT'])]
    #[OA\Put(summary: 'Replace a station', description: 'Full update: name, address, maxPowerKw and status are required. serialNumber is optional and must equal the current value.')]
    #[OA\RequestBody(required: true, content: new Model(type: StationInput::class))]
    #[OA\Response(response: 200, description: 'The updated station.', content: new Model(type: StationView::class))]
    #[IsGranted(StationVoter::EDIT, subject: 'station')]
    public function replace(ChargingStation $station, #[MapRequestPayload(acceptFormat: 'json', serializationContext: self::STRICT_BODY)] StationInput $input): JsonResponse
    {
        $this->stations->replace($station, $input);

        return $this->json($this->view($station));
    }

    #[Route('/{id<\d+>}', name: 'api_v1_station_update', methods: ['PATCH'])]
    #[OA\Patch(summary: 'Update some fields of a station', description: 'Only the fields that are sent change. serialNumber, if sent, must equal the current value.')]
    #[OA\RequestBody(required: true, content: new Model(type: StationInput::class))]
    #[OA\Response(response: 200, description: 'The updated station.', content: new Model(type: StationView::class))]
    #[IsGranted(StationVoter::EDIT, subject: 'station')]
    public function update(ChargingStation $station, #[MapRequestPayload(acceptFormat: 'json', serializationContext: self::STRICT_BODY)] StationInput $input): JsonResponse
    {
        $this->stations->update($station, $input);

        return $this->json($this->view($station));
    }

    #[Route('/{id<\d+>}', name: 'api_v1_station_delete', methods: ['DELETE'])]
    #[OA\Delete(summary: 'Delete a station')]
    #[OA\Response(response: 204, description: 'The station was deleted.')]
    #[OA\Response(response: 409, description: 'The station has charging sessions and cannot be deleted (added with sessions, ADR-0009).', content: new Model(type: ApiProblem::class))]
    #[IsGranted(StationVoter::DELETE, subject: 'station')]
    public function delete(ChargingStation $station): Response
    {
        $this->stations->delete($station);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function view(ChargingStation $station): StationView
    {
        return $this->views([$station])[0];
    }

    /**
     * One query for the running sessions of all given stations (instead of one per station).
     *
     * @param list<ChargingStation> $stations
     *
     * @return list<StationView>
     */
    private function views(array $stations): array
    {
        $ids = array_map(static fn (ChargingStation $station): int => $station->getId() ?? throw new \LogicException('A station without an id cannot be shown.'), $stations);
        /** @var array<int, ActiveSessionSummary> $active */
        $active = $this->sessions->activeForStations($ids);

        return array_map(static function (ChargingStation $station) use ($active): StationView {
            $id = $station->getId() ?? throw new \LogicException('A station without an id cannot be shown.');

            return StationView::fromEntity($station, $active[$id] ?? null);
        }, $stations);
    }
}
