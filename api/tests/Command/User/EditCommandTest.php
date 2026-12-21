<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Command\User;

use App\Command\User\EditCommand;
use App\Entity\WebSession;
use App\Enum\WebSessionMethod;
use App\Factory\UserFactory;
use App\Repository\UserRepository;
use App\Security\Totp\TotpManager;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Command\Command;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class EditCommandTest extends KernelTestCase
{
    use CommandTestTrait;

    public function testItEditsTheProfileAndTheQuotas(): void
    {
        UserFactory::createOne(['email' => 'user@example.com']);

        $exitCode = $this->command()($this->io(), 'user@example.com', 'renamed@example.com', 'Ada', 'Lovelace', inputQuota: 123, outputQuota: 0);

        self::assertSame(Command::SUCCESS, $exitCode);
        $user = $this->users()->findOneByEmail('renamed@example.com');
        self::assertSame('Ada', $user->getFirstName());
        self::assertSame('Lovelace', $user->getLastName());
        self::assertSame(123, $user->getInputTokenQuota());
        self::assertSame(0, $user->getOutputTokenQuota());
        self::assertNull($this->users()->findOneByEmail('user@example.com'));
    }

    public function testItBlocksAndUnblocks(): void
    {
        UserFactory::createOne(['email' => 'user@example.com']);

        $this->command()($this->io(), 'user@example.com', block: true);
        self::assertTrue($this->users()->findOneByEmail('user@example.com')->isBlocked());

        $this->command()($this->io(), 'user@example.com', unblock: true);
        self::assertFalse($this->users()->findOneByEmail('user@example.com')->isBlocked());

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'user@example.com', block: true, unblock: true));
        self::assertStringContainsString('mutually exclusive', $this->printed());
    }

    public function testBlockingClosesEveryOpenSession(): void
    {
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new WebSession($user, hash('sha256', 'a-browser'), WebSessionMethod::PASSWORD, new \DateTimeImmutable()));
        $em->flush();

        $this->command()($this->io(), 'user@example.com', block: true);

        self::assertSame(0, $em->getRepository(WebSession::class)->count());
    }

    public function testItRemovesTheAuthenticatorApp(): void
    {
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $totp = self::getContainer()->get(TotpManager::class);
        $setup = $totp->beginSetup($user);
        $totp->confirmSetup($user, TOTP::createFromSecret($setup['secret'], new NativeClock())->now());
        self::assertTrue($totp->isEnabled($user));

        self::assertSame(Command::SUCCESS, $this->command()($this->io(), 'user@example.com', disableTotp: true));

        self::assertFalse($totp->isEnabled($user));
    }

    public function testItRefusesBadInput(): void
    {
        UserFactory::createOne(['email' => 'user@example.com']);
        UserFactory::createOne(['email' => 'taken@example.com']);

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'ghost@example.com', first: 'x'));
        self::assertStringContainsString('No user', $this->printed());

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'user@example.com'));
        self::assertStringContainsString('Nothing to change', $this->printed());

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'user@example.com', 'taken@example.com'));
        self::assertStringContainsString('already exists', $this->printed());

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'user@example.com', 'nope'));
        self::assertStringContainsString('not a valid email', $this->printed());

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'user@example.com', inputQuota: -1));
        self::assertStringContainsString('zero or positive', $this->printed());
    }

    public function testItGivesAndTakesTheAdministratorRole(): void
    {
        UserFactory::createOne(['email' => 'first@example.com', 'roles' => ['ROLE_ADMIN']]);
        UserFactory::createOne(['email' => 'user@example.com']);

        self::assertSame(Command::SUCCESS, $this->command()($this->io(), 'user@example.com', admin: true));
        self::assertTrue($this->users()->findOneByEmail('user@example.com')->isAdmin());

        self::assertSame(Command::SUCCESS, $this->command()($this->io(), 'user@example.com', noAdmin: true));
        self::assertFalse($this->users()->findOneByEmail('user@example.com')->isAdmin());

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'user@example.com', admin: true, noAdmin: true));
        self::assertStringContainsString('mutually exclusive', $this->printed());
    }

    public function testTheLastAdministratorKeepsTheRoleAndStaysUnblocked(): void
    {
        UserFactory::createOne(['email' => 'boss@example.com', 'roles' => ['ROLE_ADMIN']]);

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'boss@example.com', noAdmin: true));
        self::assertStringContainsString('last administrator', $this->printed());
        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'boss@example.com', block: true));

        $boss = $this->users()->findOneByEmail('boss@example.com');
        self::assertTrue($boss->isAdmin());
        self::assertFalse($boss->isBlocked());
    }

    private function command(): EditCommand
    {
        return self::getContainer()->get(EditCommand::class);
    }

    private function users(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }
}
