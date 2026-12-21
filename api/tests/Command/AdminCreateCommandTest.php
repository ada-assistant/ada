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

namespace App\Tests\Command;

use App\Command\AdminCreateCommand;
use App\Entity\User;
use App\Entity\WebSession;
use App\Enum\WebSessionMethod;
use App\Factory\UserFactory;
use App\Mailer\Mailer;
use App\Repository\UserRepository;
use App\User\UserAdministration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AdminCreateCommandTest extends KernelTestCase
{
    private BufferedOutput $output;

    public function testItCreatesAnAdministratorAndMailsTheLinkToChooseAPassword(): void
    {
        $exitCode = $this->command()($this->io(), ' Boss@Example.com ', 'Ada', 'Lovelace');

        self::assertSame(Command::SUCCESS, $exitCode);
        $user = $this->users()->findOneByEmail('boss@example.com');
        self::assertTrue($user->isAdmin());
        self::assertSame('Ada', $user->getFirstName());
        self::assertTrue($user->hasPassword());
        self::assertEmailCount(1);
        // the mail carries the way in: the generated password is not printed
        self::assertStringNotContainsString('Generated password', $this->output->fetch());
    }

    public function testWithoutAMailTheGeneratedPasswordIsPrintedAndATypedOneIsNot(): void
    {
        $this->command()($this->io(), 'boss@example.com', noEmail: true);
        self::assertStringContainsString('Generated password', $this->output->fetch());
        self::assertEmailCount(0);

        $this->command()($this->io(), 'second@example.com', password: 'a-long-typed-password', noEmail: true);
        self::assertStringNotContainsString('Generated password', $this->output->fetch());
        $second = $this->users()->findOneByEmail('second@example.com');
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($second, 'a-long-typed-password'));
    }

    public function testThePasswordCanBeAskedWithoutEcho(): void
    {
        self::assertSame(Command::SUCCESS, $this->command()($this->io(['typed-at-the-prompt']), 'boss@example.com', askPassword: true, noEmail: true));
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($this->users()->findOneByEmail('boss@example.com'), 'typed-at-the-prompt'));

        self::assertSame(Command::FAILURE, $this->command()($this->io(['']), 'empty@example.com', askPassword: true));
        self::assertNull($this->users()->findOneByEmail('empty@example.com'));
    }

    public function testAnExistingAccountIsMadeAnAdministratorAndKeepsEverythingElse(): void
    {
        $user = UserFactory::createOne(['email' => 'user@example.com', 'firstName' => 'Grace']);
        $hash = $user->getPassword();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new WebSession($user, hash('sha256', 'a-browser'), WebSessionMethod::PASSWORD, new \DateTimeImmutable()));
        $em->flush();

        // the options of a creation are ignored: nothing of the account is rewritten
        $exitCode = $this->command()($this->io(), 'USER@example.com', 'Other', password: 'ignored');

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('is now an administrator', $this->output->fetch());
        $user = $this->users()->findOneByEmail('user@example.com');
        self::assertTrue($user->isAdmin());
        self::assertSame('Grace', $user->getFirstName());
        self::assertSame($hash, $user->getPassword());
        self::assertEmailCount(0);
        // the session token kept the old roles: the account signs in again
        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM web_session'));
    }

    public function testAnAdministratorIsLeftAsItIs(): void
    {
        UserFactory::createOne(['email' => 'boss@example.com', 'roles' => [User::ROLE_ADMIN]]);

        self::assertSame(Command::SUCCESS, $this->command()($this->io(), 'boss@example.com'));
        self::assertStringContainsString('already an administrator', $this->output->fetch());
    }

    public function testABlockedAccountIsPromotedWithAWarning(): void
    {
        UserFactory::createOne(['email' => 'user@example.com', 'isBlocked' => true]);

        $this->command()($this->io(), 'user@example.com');

        self::assertStringContainsString('This account is blocked', $this->output->fetch());
    }

    public function testAnInvalidAddressIsRefused(): void
    {
        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'not-an-email'));
        self::assertStringContainsString('not a valid email', $this->output->fetch());
    }

    public function testAMailThatCannotBeSentIsAWarningAndTheAccountStillExists(): void
    {
        $helper = $this->createStub(ResetPasswordHelperInterface::class);
        $helper->method('generateResetToken')->willThrowException(new \RuntimeException('Mailer is down'));
        $command = new AdminCreateCommand($this->users(), self::getContainer()->get(UserAdministration::class), $helper, self::getContainer()->get(Mailer::class));

        self::assertSame(Command::SUCCESS, $command($this->io(), 'down@example.com'));

        self::assertTrue($this->users()->findOneByEmail('down@example.com')->isAdmin());
        $output = $this->output->fetch();
        self::assertStringContainsString('could not be sent: Mailer is down', $output);
        // nobody was told the generated password through the mail: it is printed instead
        self::assertStringContainsString('Generated password', $output);
    }

    /**
     * @param list<string> $answers lines typed at an interactive prompt, if any
     */
    private function io(array $answers = []): SymfonyStyle
    {
        $input = new ArrayInput([]);
        $input->setInteractive([] !== $answers);
        if ([] !== $answers) {
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, implode("\n", $answers)."\n");
            rewind($stream);
            $input->setStream($stream);
        }

        $this->output = new BufferedOutput();

        return new SymfonyStyle($input, $this->output);
    }

    private function command(): AdminCreateCommand
    {
        return self::getContainer()->get(AdminCreateCommand::class);
    }

    private function users(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }
}
