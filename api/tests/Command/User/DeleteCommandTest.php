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

use App\Command\User\DeleteCommand;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class DeleteCommandTest extends KernelTestCase
{
    use CommandTestTrait;

    public function testItDeletesAConfirmedUserWithTheirData(): void
    {
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        ConversationFactory::createOne(['owner' => $user]);

        $exitCode = $this->command()($this->io(['yes']), 'user@example.com');

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertNull($this->users()->findOneByEmail('user@example.com'));
        self::assertStringContainsString('User deleted', $this->printed());
    }

    public function testItKeepsTheUserWhenTheConfirmationIsDeclined(): void
    {
        UserFactory::createOne(['email' => 'user@example.com']);

        $exitCode = $this->command()($this->io(['no']), 'user@example.com');

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertNotNull($this->users()->findOneByEmail('user@example.com'));
        self::assertStringContainsString('Aborted', $this->printed());
    }

    public function testItDoesNotAskWhenForced(): void
    {
        UserFactory::createOne(['email' => 'user@example.com']);

        $exitCode = $this->command()($this->io(), 'user@example.com', force: true);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertNull($this->users()->findOneByEmail('user@example.com'));
    }

    public function testItRefusesAnUnknownUser(): void
    {
        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'ghost@example.com', force: true));
        self::assertStringContainsString('No user', $this->printed());
    }

    public function testItRefusesToDeleteTheLastAdministrator(): void
    {
        UserFactory::createOne(['email' => 'boss@example.com', 'roles' => ['ROLE_ADMIN']]);

        self::assertSame(Command::FAILURE, $this->command()($this->io(), 'boss@example.com', force: true));
        self::assertStringContainsString('last administrator', $this->printed());
        self::assertNotNull($this->users()->findOneByEmail('boss@example.com'));
    }

    private function command(): DeleteCommand
    {
        return self::getContainer()->get(DeleteCommand::class);
    }

    private function users(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }
}
