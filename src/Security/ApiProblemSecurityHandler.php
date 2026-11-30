<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\ApiProblem;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Answers every security failure of the API firewall in the same problem+json shape as all other API errors:
 * - start():                   nobody is signed in and the route needs it -> 401 (the "entry point")
 * - onAuthenticationFailure(): wrong password, bad or expired token, too many attempts -> 401 / 429
 * - handle():                  signed in but not allowed -> 403
 *
 * The messages are deliberately generic: they never say whether the e-mail or the password was wrong.
 */
final class ApiProblemSecurityHandler implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface, AccessDeniedHandlerInterface
{
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->problem(Response::HTTP_UNAUTHORIZED, 'Authentication is required. Send "Authorization: Bearer <token>".');
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            return $this->problem(Response::HTTP_TOO_MANY_REQUESTS, 'Too many failed login attempts. Try again later.');
        }

        return $this->problem(Response::HTTP_UNAUTHORIZED, 'Invalid credentials.');
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): Response
    {
        return $this->problem(Response::HTTP_FORBIDDEN, 'You do not have permission to perform this action.');
    }

    private function problem(int $status, string $detail): JsonResponse
    {
        $problem = new ApiProblem('about:blank', Response::$statusTexts[$status] ?? 'Error', $status, $detail);
        $headers = ['Content-Type' => 'application/problem+json'];
        if (Response::HTTP_UNAUTHORIZED === $status) {
            $headers['WWW-Authenticate'] = 'Bearer';
        }

        return new JsonResponse($problem->toArray(), $status, $headers);
    }
}
