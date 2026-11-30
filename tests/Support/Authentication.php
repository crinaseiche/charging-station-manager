<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;
use App\Security\ApiTokenService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Creates synthetic users in the TEST database and signs requests in, for the web (session) and for the API (bearer token).
 * Requires the using class to extend a Symfony test case that provides self::getContainer().
 */
trait Authentication
{
    private function createUser(string $role = 'ROLE_ADMIN', string $email = 'tester@example.test', string $password = 'test-password'): User
    {
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User($email, [$role], 'placeholder');
        $user->setPassword($hasher->hashPassword($user, $password));

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    /** Signs the browser in through the session (the "main" firewall). */
    private function loginAs(KernelBrowser $client, string $role = 'ROLE_ADMIN'): User
    {
        $user = $this->createUser($role);
        $client->loginUser($user);

        return $user;
    }

    /** Returns the value of an Authorization header for a user (a real token, stored hashed in the test database). */
    private function bearerFor(User $user): string
    {
        $tokens = self::getContainer()->get(ApiTokenService::class);

        return 'Bearer '.$tokens->issue($user)['token'];
    }
}
