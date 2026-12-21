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

use App\Command\User\CreateCommand;
use App\Factory\UserFactory;
use App\Mailer\Mailer;
use App\Repository\UserRepository;
use App\User\UserAdministration;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class CreateCommandTest extends KernelTestCase
{
    use CommandTestTrait;

    public function testItCreatesAUserAndMailsAWelcomeLink(): void
    {
        $exitCode = $this->command()($this->io(), 'new@example.com', 'Ada', 'Lovelace');

        self::assertSame(Command::SUCCESS, $exitCode);
        $user = $this->users()->findOneByEmail('new@example.com');
        self::assertNotNull($user);
        self::assertSame('Ada', $user->getFirstName());
        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailAddressContains($email, 'To', 'new@example.com');
        $output = $this->printed();
        self::assertStringContainsString('User created: new@example.com', $output);
        self::assertStringContainsString('welcome email was sent', $output);
        // the account is reachable through the mailed link, so no password is printed
        self::assertStringNotContainsString('Generated password', $output);
    }

    public function testNoEmailPrintsTheGeneratedPassword(): void
    {
        $exitCode = $this->command()($this->io(), 'quiet@example.com', noEmail: true);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertEmailCount(0);
        self::assertStringContainsString('Generated password', $this->printed());
    }

    public function testAnExplicitPasswordIsHashedAndNeverPrinted(): void
    {
        $this->command()($this->io(), 'pw@example.com', password: 'mypassword', noEmail: true);

        $user = $this->users()->findOneByEmail('pw@example.com');
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'mypassword'));
        self::assertStringNotContainsString('mypassword', $this->printed());
    }

    public function testAnSsoOnlyAccountHasNoPasswordAndNoWelcomeLink(): void
    {
        $exitCode = $this->command()($this->io(), 'sso@example.com', ssoOnly: true);

        self::assertSame(Command::SUCCESS, $exitCode);
        $user = $this->users()->findOneByEmail('sso@example.com');
        self::assertNotNull($user);
        self::assertFalse($user->hasPassword());
        self::assertEmailCount(0);
        self::assertStringNotContainsString('Generated password', $this->printed());
    }

    public function testAnSsoOnlyAccountRefusesAPassword(): void
    {
        $exitCode = $this->command()($this->io(), 'sso@example.com', password: 'secret', ssoOnly: true);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertNull($this->users()->findOneByEmail('sso@example.com'));
    }

    public function testAPasswordCanBeTypedInsteadOfPassedOnTheCommandLine(): void
    {
        $this->command()($this->io(['typed-password']), 'asked@example.com', askPassword: true, noEmail: true);

        $user = $this->users()->findOneByEmail('asked@example.com');
        self::assertNotNull($user);
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'typed-password'));
        $output = $this->printed();
        self::assertStringNotContainsString('typed-password', $output);
        self::assertStringNotContainsString('Generated password', $output);
    }

    public function testAnExistingOrInvalidEmailIsRefused(): void
    {
        UserFactory::createOne(['email' => 'taken@example.com']);

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'taken@example.com'));
        self::assertStringContainsString('already exists', $this->printed());

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'not-an-email'));
        self::assertStringContainsString('not a valid email', $this->printed());
        self::assertEmailCount(0);
    }

    public function testAMailThatCannotBeSentIsAWarningAndTheUserStillExists(): void
    {
        $helper = $this->createStub(ResetPasswordHelperInterface::class);
        $helper->method('generateResetToken')->willThrowException(new \RuntimeException('Mailer is down'));
        $command = new CreateCommand(
            self::getContainer()->get(UserAdministration::class),
            $helper,
            self::getContainer()->get(Mailer::class),
        );

        $exitCode = $command($this->io(), 'down@example.com');

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertNotNull($this->users()->findOneByEmail('down@example.com'));
        $output = $this->printed();
        self::assertStringContainsString('could not be sent: Mailer is down', $output);
        // nobody was told the generated password through the mail: it is printed instead
        self::assertStringContainsString('Generated password', $output);
    }

    public function testItCreatesAnAdministrator(): void
    {
        self::assertSame(Command::SUCCESS, $this->command()($this->io(), 'boss@example.com', noEmail: true, admin: true));

        self::assertTrue($this->users()->findOneByEmail('boss@example.com')->isAdmin());
    }

    private function command(): CreateCommand
    {
        return self::getContainer()->get(CreateCommand::class);
    }

    private function users(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }
}
