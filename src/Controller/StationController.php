<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ChargingStation;
use App\Enum\StationOccupancy;
use App\Enum\StationStatus;
use App\Form\ChargingStationType;
use App\Repository\ChargingSessionRepository;
use App\Repository\ChargingStationRepository;
use App\Security\Voter\StationVoter;
use App\Service\DuplicateSerialNumberException;
use App\Service\StationHasSessionsException;
use App\Service\StationService;
use App\Web\StationListInput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Web interface for managing charging stations (list, create, show, edit, delete).
 *
 * A station that does not exist makes Symfony answer 404: the entity argument is loaded from
 * the "{id}" route parameter and a missing row throws NotFoundHttpException.
 */
#[Route('/stations')]
final class StationController extends AbstractController
{
    #[Route('', name: 'app_station_index', methods: ['GET'])]
    public function index(Request $request, ChargingStationRepository $stations, ChargingSessionRepository $sessions): Response
    {
        // Forgiving: a bad value in the URL is ignored or clamped, never an error page (the REST API is the strict one).
        $input = StationListInput::fromQuery($request->query->all());

        // Count first: the number of pages is needed to clamp a page that is too far (?page=999) to the last one.
        $meta = $input->meta($stations->countMatching($input->toQuery(1)));
        $list = $meta->total > 0 ? $stations->search($input->toQuery($meta->page)) : [];
        $ids = array_map(static fn (ChargingStation $station): int => $station->getId() ?? 0, $list);

        return $this->render('station/index.html.twig', [
            'stations' => $list,
            // The same envelope as the REST API (an empty result: page 1, pages 0, total 0).
            'meta' => $meta,
            'filters' => $input->filters(),
            'input' => $input,
            'statuses' => StationStatus::cases(),
            'occupancies' => StationOccupancy::cases(),
            // Two queries for the whole page, whatever the number of stations (no N+1).
            'activeSessions' => $sessions->activeForStations($ids),
            // Only admins can delete, so only they need to know which stations have a history (Delete is hidden there).
            'withHistory' => $this->isGranted('ROLE_ADMIN') ? $sessions->stationIdsWithSessions($ids) : [],
        ]);
    }

    #[Route('/new', name: 'app_station_new', methods: ['GET', 'POST'])]
    public function new(Request $request, StationService $stations): Response
    {
        $form = $this->createForm(ChargingStationType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $station = $form->getData();
            assert($station instanceof ChargingStation);

            try {
                $stations->add($station);
            } catch (DuplicateSerialNumberException) {
                // Another request saved the same serial number between validation and insert.
                $form->get('serialNumber')->addError(new FormError('A charging station with this serial number already exists.'));

                return $this->renderFormPage('station/new.html.twig', $form);
            }

            $this->addFlash('success', sprintf('Charging station "%s" was created.', $station->getName()));

            return $this->redirectToRoute('app_station_show', ['id' => $station->getId()]);
        }

        return $this->renderFormPage('station/new.html.twig', $form);
    }

    #[Route('/{id<\d+>}', name: 'app_station_show', methods: ['GET'])]
    public function show(ChargingStation $station, ChargingSessionRepository $sessions): Response
    {
        return $this->render('station/show.html.twig', [
            'station' => $station,
            'activeSession' => $sessions->findActiveForStation($station),
            'hasHistory' => $sessions->existsForStation($station),
        ]);
    }

    #[Route('/{id<\d+>}/edit', name: 'app_station_edit', methods: ['GET', 'POST'])]
    #[IsGranted(StationVoter::EDIT, subject: 'station')]
    public function edit(ChargingStation $station, Request $request, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createForm(ChargingStationType::class, $station, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();
            $this->addFlash('success', sprintf('Charging station "%s" was updated.', $station->getName()));

            return $this->redirectToRoute('app_station_show', ['id' => $station->getId()]);
        }

        return $this->renderFormPage('station/edit.html.twig', $form, ['station' => $station]);
    }

    /**
     * GET shows the confirmation page and never deletes anything. POST deletes, protected by a CSRF token.
     */
    #[Route('/{id<\d+>}/delete', name: 'app_station_delete', methods: ['GET', 'POST'])]
    #[IsGranted(StationVoter::DELETE, subject: 'station')]
    public function delete(ChargingStation $station, Request $request, StationService $stations): Response
    {
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('delete-station-'.$station->getId(), $request->request->getString('_token'))) {
                $this->addFlash('error', 'The security token is invalid, the charging station was not deleted. Please try again.');

                return $this->redirectToRoute('app_station_delete', ['id' => $station->getId()]);
            }

            $name = $station->getName();
            try {
                $stations->delete($station);
            } catch (StationHasSessionsException $e) {
                $this->addFlash('error', $e->getMessage());

                return $this->redirectToRoute('app_station_show', ['id' => $station->getId()]);
            }
            $this->addFlash('success', sprintf('Charging station "%s" was deleted.', $name));

            return $this->redirectToRoute('app_station_index');
        }

        return $this->render('station/delete.html.twig', ['station' => $station]);
    }

    /**
     * Renders a form page. An invalid submission is answered with 422, the status Symfony
     * and Turbo expect for a form that has to be shown again with its errors.
     *
     * @param FormInterface<mixed> $form
     * @param array<string, mixed> $parameters
     */
    private function renderFormPage(string $template, FormInterface $form, array $parameters = []): Response
    {
        $status = $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;

        return $this->render($template, ['form' => $form] + $parameters, new Response(status: $status));
    }
}
