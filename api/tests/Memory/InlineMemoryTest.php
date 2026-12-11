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

namespace App\Tests\Memory;

use App\Ai\ConversationContext;
use App\Entity\Conversation;
use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Memory\UserMemoryProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The prompt-prefix contract behind `inline_memory: false` (config.test.json's `private` tier),
 * end to end through the container: the `# Memory` section of two users with nothing in common,
 * before and after one of them gains facts, is the same bytes. A self-hosted backend re-uses its
 * prompt cache on an exact prefix, and the nightly consolidation rewrites what an inlined section
 * would show.
 */
#[ResetDatabase]
final class InlineMemoryTest extends KernelTestCase
{
    public function testTheMemorySectionIsByteIdenticalAcrossUsersAndAfterTheStoreChanges(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $alice = UserFactory::createOne();
        $bob = UserFactory::createOne();

        $theme = (new MemoryTheme())->setOwner($alice)->setName('Cycling');
        $theme->addFact((new MemoryFact())->setContent('Rides on Sundays')->setPrivacy(PrivacyLevel::PRIVATE));
        $em->persist($theme);
        $em->flush();

        $forAlice = $this->render($alice);
        $forBob = $this->render($bob);

        self::assertSame(UserMemoryProvider::STATIC_BLOCK, $forAlice);
        self::assertSame($forAlice, $forBob);

        $em->persist((new Memory())->setOwner($bob)->setContent('Drinks tea')->setPrivacy(PrivacyLevel::PRIVATE));
        $em->flush();

        self::assertSame($forBob, $this->render($bob), 'a memory_save must not move the section by a byte');
    }

    private function render(User $owner): string
    {
        $context = self::getContainer()->get(ConversationContext::class);
        // `private` is the config.test.json tier whose model declares inline_memory: false
        $context->set((new Conversation())->setOwner($owner)->setModel('private'));

        $loaded = self::getContainer()->get(UserMemoryProvider::class)->load(new Input('gpt', new MessageBag()));

        return [] === $loaded ? '' : $loaded[0]->getContent();
    }
}
