<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\CreateDevUsersCommand;
use App\Repository\UserRepository;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CreateDevUsersCommandTest extends KernelTestCase
{
    use CleansDatabase;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->cleanDatabase(self::getContainer()->get(EntityManagerInterface::class)->getConnection());
    }

    private function tester(): CommandTester
    {
        return new CommandTester((new Application(self::bootKernel()))->find('app:dev-users:create'));
    }

    public function testItCreatesTheDevUsersWithHashedPasswordsAndIsRepeatable(): void
    {
        $tester = $this->tester();
        self::assertSame(0, $tester->execute([]));
        self::assertSame(0, $tester->execute([]), 'running it twice resets the users instead of failing');

        $users = self::getContainer()->get(UserRepository::class);
        self::assertCount(4, $users->findAll());
        $admin = $users->findOneBy(['email' => 'admin@example.test']);
        self::assertNotNull($admin);
        self::assertContains('ROLE_ADMIN', $admin->getRoles());
        self::assertNotSame('admin-dev-password', $admin->getPassword());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($admin, 'admin-dev-password'));
        $gateway = $users->findOneBy(['email' => 'gateway@example.test']);
        self::assertNotNull($gateway);
        self::assertSame(['ROLE_CHARGE_POINT'], $gateway->getRoles(), 'The charge point gateway gets no viewer role.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherEnvironments(): iterable
    {
        yield 'production' => ['prod'];
        yield 'staging' => ['staging'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('otherEnvironments')]
    public function testItRefusesToRunOutsideDevAndTest(string $environment): void
    {
        $command = new CreateDevUsersCommand(
            self::getContainer()->get(UserRepository::class),
            self::getContainer()->get(EntityManagerInterface::class),
            self::getContainer()->get(UserPasswordHasherInterface::class),
            $environment,
        );
        $tester = new CommandTester($command);

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('Refusing', $tester->getDisplay());
        self::assertCount(0, self::getContainer()->get(UserRepository::class)->findAll());
    }
}
