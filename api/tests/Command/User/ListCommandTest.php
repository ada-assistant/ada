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

use App\Command\User\ListCommand;
use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ListCommandTest extends KernelTestCase
{
    use CommandTestTrait;

    public function testItSaysSoWhenThereIsNoUser(): void
    {
        self::assertSame(Command::SUCCESS, $this->command()($this->io()));
        self::assertStringContainsString('No user yet', $this->printed());
    }

    public function testItListsUsersWithStatusAndUsage(): void
    {
        UserFactory::createOne(['email' => 'boss@example.com', 'firstName' => 'Ada', 'lastName' => 'Lovelace']);
        UserFactory::createOne(['email' => 'blocked@example.com', 'isBlocked' => true]);
        UserFactory::createOne(['email' => 'plain@example.com', 'inputTokenQuota' => 1000]);

        self::assertSame(Command::SUCCESS, $this->command()($this->io()));

        $output = $this->printed();
        self::assertStringContainsString('boss@example.com', $output);
        self::assertStringContainsString('Ada Lovelace', $output);
        self::assertStringContainsString('blocked', $output);
        self::assertStringContainsString('0 / 1,000 (0%)', $output);
    }

    private function command(): ListCommand
    {
        return self::getContainer()->get(ListCommand::class);
    }
}
