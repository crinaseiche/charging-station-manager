<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Api\ApiProblem;
use App\Api\CurrentUserView;
use App\Api\LoginInput;
use App\Api\TokenView;
use App\Security\ApiTokenService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Authentication endpoints of the REST API. Signing in is handled by the firewall (json_login), not here.
 */
#[Route('/api/v1/auth')]
#[OA\Tag(name: 'Authentication')]
#[OA\Response(response: 'default', description: 'Error. Problem details, content type application/problem+json.', content: new Model(type: ApiProblem::class))]
final class AuthController extends AbstractController
{
    /**
     * A JSON request never reaches this method: the json_login authenticator answers it first. Only a request
     * the authenticator ignores (form data, no or another content type) gets here: that is the client's mistake,
     * so the answer is 415 (problem+json), not a server error.
     */
    #[Route('/token', name: 'api_auth_token_create', methods: ['POST'])]
    #[OA\Post(summary: 'Sign in and receive an API token', description: 'Send e-mail and password as JSON (Content-Type: application/json). The token is valid for one hour. After 5 failed attempts in 5 minutes the answer is 429.', security: [])]
    #[OA\RequestBody(required: true, content: new Model(type: LoginInput::class))]
    #[OA\Response(response: 200, description: 'The bearer token (shown only once).', content: new Model(type: TokenView::class))]
    #[OA\Response(response: 415, description: 'The credentials were not sent as JSON.')]
    public function create(): never
    {
        throw new UnsupportedMediaTypeHttpException('Send the credentials as JSON with the header "Content-Type: application/json".');
    }

    /**
     * A POST on its own URL (not DELETE /token): the json_login authenticator reacts to its check_path for every
     * method, so a body-less DELETE sent with a JSON content type would be treated as a login attempt.
     */
    #[Route('/logout', name: 'api_auth_logout', methods: ['POST'])]
    #[OA\Post(summary: 'Revoke the token used for this request (sign out)')]
    #[OA\Response(response: 204, description: 'The token no longer works.')]
    public function logout(Request $request, ApiTokenService $tokens): Response
    {
        $header = (string) $request->headers->get('Authorization');
        $tokens->revoke(preg_replace('/^Bearer\s+/i', '', $header) ?? '');

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/me', name: 'api_auth_me', methods: ['GET'])]
    #[OA\Get(summary: 'Who am I?', description: 'Returns the signed-in user and the roles (a role includes the roles below it).')]
    #[OA\Response(response: 200, description: 'The current user.', content: new Model(type: CurrentUserView::class))]
    public function me(#[\Symfony\Component\Security\Http\Attribute\CurrentUser] UserInterface $user, RoleHierarchyInterface $roleHierarchy): JsonResponse
    {
        // The stored roles plus every role they include (admin => operator => viewer), as security.yaml defines.
        return $this->json(new CurrentUserView($user->getUserIdentifier(), array_values($roleHierarchy->getReachableRoleNames($user->getRoles()))));
    }
}
