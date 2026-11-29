<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Api\ApiProblem;
use App\Service\ConflictException;
use App\Service\StationNotFoundException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Turns every exception raised under /api/ into a JSON "problem details" response (RFC 9457),
 * so API clients always get the same error shape, also for URLs that match no route.
 * The web interface keeps its own error pages.
 */
final class ApiExceptionListener
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    #[AsEventListener]
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }

        $exception = $event->getThrowable();
        $headers = [];

        // MapRequestPayload wraps a ValidationFailedException in an HttpException (422).
        $validation = $exception instanceof ValidationFailedException ? $exception : $exception->getPrevious();

        if ($validation instanceof ValidationFailedException) {
            $problem = $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, 'The request data is invalid.', $this->violations($validation->getViolations()));
        } elseif ($exception instanceof ExtraAttributesException) {
            $violations = array_values(array_map(
                static fn (string $field): array => ['field' => $field, 'message' => 'This field is not allowed.'],
                $exception->getExtraAttributes(),
            ));
            $problem = $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, 'The request data is invalid.', $violations);
        } elseif ($exception instanceof ConflictException) {
            $problem = $this->problem(Response::HTTP_CONFLICT, $exception->getMessage());
        } elseif ($exception instanceof StationNotFoundException) {
            $problem = $this->problem(Response::HTTP_NOT_FOUND, 'The requested resource was not found.');
        } elseif ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();
            // The default 404 message names internal classes, so it is replaced.
            $detail = Response::HTTP_NOT_FOUND === $status ? 'The requested resource was not found.' : $exception->getMessage();
            $problem = $this->problem($status, $detail);
            $headers = $exception->getHeaders();
        } else {
            $this->logger->error('Unhandled exception in the API.', ['exception' => $exception]);
            $problem = $this->problem(Response::HTTP_INTERNAL_SERVER_ERROR, 'An unexpected error occurred.');
        }

        $event->setResponse(new JsonResponse(
            $problem->toArray(),
            $problem->status,
            $headers + ['Content-Type' => 'application/problem+json'],
        ));
    }

    /**
     * @param list<array{field: string, message: string}>|null $violations
     */
    private function problem(int $status, string $detail, ?array $violations = null): ApiProblem
    {
        return new ApiProblem('about:blank', Response::$statusTexts[$status] ?? 'Error', $status, $detail, $violations);
    }

    /**
     * @return list<array{field: string, message: string}>
     */
    private function violations(ConstraintViolationListInterface $list): array
    {
        $violations = [];
        foreach ($list as $violation) {
            $violations[] = ['field' => $violation->getPropertyPath(), 'message' => (string) $violation->getMessage()];
        }

        return $violations;
    }
}
