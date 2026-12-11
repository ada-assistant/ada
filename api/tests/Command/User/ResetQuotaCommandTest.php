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

use App\Command\User\ResetQuotaCommand;
use App\Entity\UserTokenUsage;
use App\Factory\UserFactory;
use App\Quota\TokenQuotaManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ResetQuotaCommandTest extends KernelTestCase
{
    use CommandTestTrait;

    public function testItZeroesTheUsageOfTheCurrentMonth(): void
    {
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $row = new UserTokenUsage($user, (new \DateTimeImmutable('first day of this month'))->format('Y-m'));
        $row->setInputTokens(500)->setOutputTokens(200);
        $em->persist($row);
        $em->flush();

        $exitCode = self::getContainer()->get(ResetQuotaCommand::class)($this->io(), 'user@example.com');

        self::assertSame(Command::SUCCESS, $exitCode);
        $em->clear();
        $usage = self::getContainer()->get(TokenQuotaManager::class)->getUsage($em->find($user::class, $user->getId()));
        self::assertSame(0, $usage->inputUsed);
        self::assertSame(0, $usage->outputUsed);
    }

    public function testItRefusesAnUnknownUser(): void
    {
        $exitCode = self::getContainer()->get(ResetQuotaCommand::class)($this->io(), 'ghost@example.com');

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('No user', $this->printed());
    }
}
