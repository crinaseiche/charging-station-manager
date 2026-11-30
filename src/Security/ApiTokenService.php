<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiToken;
use App\Entity\User;
use App\Repository\ApiTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Issues, checks and revokes opaque API tokens.
 *
 * Why opaque tokens and not JWT: one DB lookup per request buys instant revocation, no signing key to
 * manage or rotate and no claims to keep in sync with roles. JWT would avoid the lookup but cannot be
 * revoked before it expires (see docs/learning/security.md).
 */
final class ApiTokenService
{
    public const PREFIX = 'csm_';

    /** A user can hold this many valid tokens; issuing one more revokes the oldest. */
    public const MAX_ACTIVE_TOKENS_PER_USER = 10;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ApiTokenRepository $tokens,
        private readonly ClockInterface $clock,
        #[Autowire('%app.api_token.ttl_seconds%')]
        private readonly int $ttlSeconds,
    ) {
    }

    /**
     * Creates a token for the user and returns its plain text. This is the only moment the plain text
     * exists: only its hash is stored.
     *
     * @return array{token: string, expiresAt: \DateTimeImmutable}
     */
    public function issue(User $user): array
    {
        $plain = self::PREFIX.bin2hex(random_bytes(32));
        $now = $this->clock->now();
        $expiresAt = $now->modify(sprintf('+%d seconds', $this->ttlSeconds));

        $this->makeRoomFor($user, $now);
        $this->entityManager->persist(new ApiToken($user, self::hash($plain), $now, $expiresAt));
        $this->entityManager->flush();

        return ['token' => $plain, 'expiresAt' => $expiresAt];
    }

    /** Returns the valid (not expired) token row for a plain-text token, or null. */
    public function find(string $plain): ?ApiToken
    {
        $token = $this->tokens->findOneByHash(self::hash($plain));

        return null === $token || $token->isExpiredAt($this->clock->now()) ? null : $token;
    }

    /** Revokes a token. Returns false when it did not exist. */
    public function revoke(string $plain): bool
    {
        $token = $this->tokens->findOneByHash(self::hash($plain));
        if (null === $token) {
            return false;
        }

        $this->entityManager->remove($token);
        $this->entityManager->flush();

        return true;
    }

    /** Deletes every expired token. Run regularly by the scheduler and by app:tokens:purge-expired. */
    public function purgeExpired(): int
    {
        return $this->tokens->deleteExpired($this->clock->now());
    }

    /**
     * Keeps the table from growing without limit: drops the user's expired tokens and, if the user is at
     * the cap, the oldest valid ones (a script that signs in in a loop cannot create unlimited rows).
     */
    private function makeRoomFor(User $user, \DateTimeImmutable $now): void
    {
        $valid = [];
        foreach ($this->tokens->findForUser($user) as $token) {
            if ($token->isExpiredAt($now)) {
                $this->entityManager->remove($token);
            } else {
                $valid[] = $token;
            }
        }

        foreach (\array_slice($valid, 0, max(0, \count($valid) - self::MAX_ACTIVE_TOKENS_PER_USER + 1)) as $oldest) {
            $this->entityManager->remove($oldest);
        }
    }

    private static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
