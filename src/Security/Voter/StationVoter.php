<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Decides what a user may do with ONE station (an object-level rule; URL-level rules are in security.yaml).
 *
 * - STATION_EDIT:   admins always; operators only while the station is NOT in maintenance (a station that
 *                   is being serviced is locked for operators, an admin has to release it). An operator
 *                   may still PUT/PATCH a station INTO maintenance (taking it out of service is a safe
 *                   action); only an admin can bring it back. This asymmetry is intended.
 * - STATION_DELETE: admins only.
 *
 * A voter returns "grant" or "deny" for an attribute and a subject it supports; Symfony asks every voter
 * and, with the default "affirmative" strategy, allows access if at least one voter grants it.
 *
 * @extends Voter<string, ChargingStation>
 */
final class StationVoter extends Voter
{
    public const EDIT = 'STATION_EDIT';
    public const DELETE = 'STATION_DELETE';

    public function __construct(private readonly AccessDecisionManagerInterface $accessDecisionManager)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::EDIT, self::DELETE], true) && $subject instanceof ChargingStation;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        if (!$token->getUser() instanceof UserInterface) {
            return false;
        }

        // Ask about the token we were given (not the current request's), so the answer is correct for any user.
        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        return self::EDIT === $attribute
            && $this->accessDecisionManager->decide($token, ['ROLE_OPERATOR'])
            && StationStatus::Maintenance !== $subject->getStatus();
    }
}
