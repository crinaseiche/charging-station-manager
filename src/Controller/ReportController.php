<?php

declare(strict_types=1);

namespace App\Controller;

use App\Api\SessionReportQuery;
use App\Enum\ReportGroupBy;
use App\Report\SessionReportService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Minimal report page (operators and admins): the same service as the API.
 */
final class ReportController extends AbstractController
{
    #[Route('/reports', name: 'app_report_index', methods: ['GET'])]
    public function index(Request $request, SessionReportService $reports, ValidatorInterface $validator): Response
    {
        $requestedGrouping = $request->query->getString('groupBy', 'station');
        $groupBy = ReportGroupBy::tryFrom($requestedGrouping) ?? ReportGroupBy::Station;
        $query = new SessionReportQuery(
            '' === $request->query->getString('from') ? null : $request->query->getString('from'),
            '' === $request->query->getString('to') ? null : $request->query->getString('to'),
            $groupBy,
        );

        $report = null;
        $errors = $validator->validate($query);
        if (null === ReportGroupBy::tryFrom($requestedGrouping)) {
            $errors->add(new \Symfony\Component\Validator\ConstraintViolation(sprintf('Unknown grouping "%s" (use station or day).', $requestedGrouping), null, [], $query, 'groupBy', $requestedGrouping));
        }
        if (0 === \count($errors)) {
            try {
                $report = $reports->reportFor($query);
            } catch (ValidationFailedException $e) {
                $errors = $e->getViolations();
            }
        }

        return $this->render('report/index.html.twig', [
            'query' => $query,
            'report' => $report,
            'errors' => $errors,
            'groupings' => ReportGroupBy::cases(),
        ], new Response(status: $report instanceof \App\Report\SessionReport || 0 === \count($errors) ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
