<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * Called by json_login after a correct e-mail and password: issues the API token and returns it once.
 */
final class ApiTokenSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(private readonly ApiTokenService $tokens)
    {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            throw new \LogicException('The API firewall authenticates App\Entity\User objects only.');
        }

        $issued = $this->tokens->issue($user);

        return new JsonResponse([
            'tokenType' => 'Bearer',
            'token' => $issued['token'],
            'expiresAt' => $issued['expiresAt']->format(\DATE_ATOM),
        ]);
    }
}
