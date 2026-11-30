<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Api\ApiProblem;
use App\Api\SessionReportQuery;
use App\Report\SessionReport;
use App\Report\SessionReportService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reporting API: charging activity and revenue per station or per day. Operators and admins only
 * (access_control in security.yaml).
 */
#[Route('/api/v1/reports')]
#[OA\Tag(name: 'Reports')]
#[OA\Response(response: 'default', description: 'Error. Problem details, content type application/problem+json.', content: new Model(type: ApiProblem::class))]
final class ReportController extends AbstractController
{
    public function __construct(private readonly SessionReportService $reports)
    {
    }

    #[Route('/sessions', name: 'api_v1_report_sessions', methods: ['GET'])]
    #[OA\Get(
        summary: 'Sessions, energy and revenue',
        description: 'Completed sessions that ended in the period (UTC days, both ends included, at most 366 days), summed in the database. "billed" is what the sessions cost, "paid" is what succeeded payments cover. Needs ROLE_OPERATOR.',
    )]
    #[OA\Response(response: 200, description: 'The report.', content: new Model(type: SessionReport::class))]
    public function sessions(#[MapQueryString] SessionReportQuery $query = new SessionReportQuery()): JsonResponse
    {
        return $this->json($this->reports->reportFor($query));
    }
}
