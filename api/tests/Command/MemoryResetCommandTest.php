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

use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Repository\ConversationRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class MemoryResetCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function seed(User $user, string $theme): void
    {
        $entity = (new MemoryTheme())->setOwner($user)->setName($theme);
        $entity->addFact((new MemoryFact())->setContent('A fact'));
        $this->em->persist($entity);
        $this->em->persist((new Memory())->setOwner($user)->setContent('A souvenir'));
        $this->em->flush();
    }

    private function tester(): CommandTester
    {
        self::bootKernel();

        return new CommandTester((new Application(self::$kernel))->find('ada:memory:reset'));
    }

    public function testItNeedsAKnownOwner(): void
    {
        $tester = $this->tester();

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('--owner', $tester->getDisplay());

        self::assertSame(1, $tester->execute(['--owner' => 'ghost@example.com']));
        self::assertStringContainsString('No user found', $tester->getDisplay());
    }

    public function testItWipesOneUsersMemoryAndRewindsTheirConversationsOnly(): void
    {
        $mine = UserFactory::createOne();
        $other = UserFactory::createOne();
        $this->seed($mine, 'Work');
        $this->seed($other, 'Work');

        $conversation = ConversationFactory::createOne(['owner' => $mine]);
        $message = ChatMessageFactory::createOne(['conversation' => $conversation]);
        $conversation->setConsolidatedUntilId((int) $message->getId());
        $this->em->flush();

        $tester = $this->tester();
        self::assertSame(0, $tester->execute(['--owner' => $mine->getEmail(), '--force' => true]));

        $this->em->clear();
        $themes = self::getContainer()->get(MemoryThemeRepository::class);
        $memories = self::getContainer()->get(MemoryRepository::class);

        self::assertSame(0, $themes->countByOwner($mine));
        self::assertSame(0, $memories->countByOwner($mine, PrivacyLevel::cases()));
        self::assertSame(1, $themes->countByOwner($other));
        self::assertSame(1, $memories->countByOwner($other, PrivacyLevel::cases()));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM memory_fact f JOIN memory_theme t ON t.id = f.theme_id WHERE t.owner_id = ?', [$mine->getId()]));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM memory_fact'));
        self::assertNull(self::getContainer()->get(ConversationRepository::class)->find($conversation->getId())?->getConsolidatedUntilId());
    }

    public function testWithoutForceADeclinedConfirmationDeletesNothing(): void
    {
        $user = UserFactory::createOne();
        $this->seed($user, 'Work');

        $tester = $this->tester();
        $tester->setInputs(['no']);

        self::assertSame(0, $tester->execute(['--owner' => $user->getEmail()]));
        self::assertStringContainsString('Nothing was deleted', $tester->getDisplay());
        self::assertSame(1, self::getContainer()->get(MemoryThemeRepository::class)->countByOwner($user));
    }
}
