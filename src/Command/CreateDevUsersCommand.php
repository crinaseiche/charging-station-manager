<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Creates (or resets) the synthetic development users, including the charge point gateway account that the charger
 * simulator (app:sim:charge) uses to report meter readings (Task 022). The passwords are public on purpose:
 * they only exist to try the application locally. The command runs in the dev and test environments only.
 */
#[AsCommand(name: 'app:dev-users:create', description: 'Create the synthetic development users (viewer, operator, admin, charge point gateway)')]
final class CreateDevUsersCommand extends Command
{
    /** @var array<string, array{roles: list<string>, password: string}> */
    public const USERS = [
        'viewer@example.test' => ['roles' => ['ROLE_VIEWER'], 'password' => 'viewer-dev-password'],
        'operator@example.test' => ['roles' => ['ROLE_OPERATOR'], 'password' => 'operator-dev-password'],
        'admin@example.test' => ['roles' => ['ROLE_ADMIN'], 'password' => 'admin-dev-password'],
        'gateway@example.test' => ['roles' => ['ROLE_CHARGE_POINT'], 'password' => 'gateway-dev-password'],
    ];

    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $hasher,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // An allow-list, not a block-list: staging, preprod or demo must refuse as well.
        if (!\in_array($this->environment, ['dev', 'test'], true)) {
            $io->error(sprintf('Refusing to create development users in the "%s" environment (only dev and test).', $this->environment));

            return Command::FAILURE;
        }

        $rows = [];
        foreach (self::USERS as $email => $definition) {
            $user = $this->users->findOneBy(['email' => $email]);
            if (null === $user) {
                $user = new User($email, $definition['roles'], 'placeholder');
                $this->entityManager->persist($user);
            }
            $user->setRoles($definition['roles']);
            $user->setPassword($this->hasher->hashPassword($user, $definition['password']));
            $rows[] = [$email, $definition['password'], implode(', ', $definition['roles'])];
        }
        $this->entityManager->flush();

        $io->success('Development users are ready (synthetic, for local use only).');
        $io->table(['E-mail', 'Password', 'Role'], $rows);

        return Command::SUCCESS;
    }
}
