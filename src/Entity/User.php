<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A person who can sign in (web) or request an API token. Only synthetic users exist (see the
 * app:dev-users:create command). The password is stored as a hash, never as text.
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_email', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $roles = [];

    #[ORM\Column(length: 255)]
    private string $password;

    /**
     * @param list<string> $roles
     */
    public function __construct(string $email, array $roles, string $hashedPassword)
    {
        $this->email = $email;
        $this->roles = $roles;
        $this->password = $hashedPassword;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    /** The identifier Symfony Security uses (the e-mail address). */
    public function getUserIdentifier(): string
    {
        \assert('' !== $this->email);

        return $this->email;
    }

    /**
     * A charge point gateway (Task 022) is a machine account: it may only report meter readings, so it does NOT get
     * ROLE_VIEWER and cannot read the API or sign in to the web interface.
     */
    public const string ROLE_CHARGE_POINT = 'ROLE_CHARGE_POINT';

    /** @return list<string> */
    public function getRoles(): array
    {
        if (\in_array(self::ROLE_CHARGE_POINT, $this->roles, true)) {
            return [self::ROLE_CHARGE_POINT];
        }

        // Every person has at least ROLE_VIEWER (the lowest role).
        return array_values(array_unique([...$this->roles, 'ROLE_VIEWER']));
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    /**
     * Required by the interface in Symfony 7.4 but deprecated since 7.3 (there is nothing to erase: the
     * plain password is never kept). Symfony does not call a method marked #[\Deprecated].
     */
    #[\Deprecated('Not used: the plain password is never stored on the user.')]
    public function eraseCredentials(): void
    {
    }

    public function setPassword(string $hashedPassword): void
    {
        $this->password = $hashedPassword;
    }

    /** @param list<string> $roles */
    public function setRoles(array $roles): void
    {
        $this->roles = $roles;
    }
}
