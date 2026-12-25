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
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Memory\UserMemoryProvider;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * MemoryPin freezes which themes a conversation reads, not what they say. The `# Memory` section sits
 * in the system message: a summary rewritten overnight would move the prompt prefix of every
 * conversation still open, and with it everything a provider had cached after it.
 */
#[ResetDatabase]
final class MemorySnapshotTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testAConversationKeepsTheMemoryItFirstReadWhateverTheNightRewrites(): void
    {
        $client = self::createClient();
        [$conversation, $theme] = $this->conversationWithMemory();

        $first = $this->memoryOf($conversation);
        self::assertStringContainsString('Hikes every weekend', $first);

        $theme->setName('Mountains')->writeSummaries('Rewritten.', 'Rewritten.');
        $theme->factsChanged();
        $this->em()->flush();

        self::assertSame($first, $this->memoryOf($conversation));
        self::assertSame($first, $this->storedSnapshot($conversation), 'a worker that starts on the next turn reads the same block');
    }

    public function testAnotherConversationReadsTheMemoryOfItsOwnFirstTurn(): void
    {
        $client = self::createClient();
        [$conversation, $theme] = $this->conversationWithMemory();
        $this->memoryOf($conversation);

        $theme->writeSummaries('Climbs now.', 'Climbs now.');
        $this->em()->flush();
        $later = ConversationFactory::createOne(['owner' => $conversation->getOwner(), 'model' => 'fast']);

        self::assertStringContainsString('Climbs now.', $this->memoryOf($later));
    }

    public function testWhatTheOwnerDeletesStopsBeingSentAtOnce(): void
    {
        $client = self::createClient();
        [$conversation, $theme] = $this->conversationWithMemory();
        $owner = $conversation->getOwner();
        \assert($owner instanceof User);
        self::assertStringContainsString('Outdoors', $this->memoryOf($conversation));

        $client->loginUser($owner);
        $this->api($client, 'DELETE', '/api/web/memory/themes/'.$theme->getId());
        self::assertResponseIsSuccessful();

        self::assertNull($this->storedSnapshot($conversation));
        $reloaded = $this->em()->find(Conversation::class, $conversation->getId());
        \assert($reloaded instanceof Conversation);
        $this->em()->refresh($reloaded);
        self::assertStringNotContainsString('Outdoors', $this->memoryOf($reloaded));
    }

    public function testReadingTheMemoryPageLeavesTheSnapshotsAlone(): void
    {
        $client = self::createClient();
        [$conversation] = $this->conversationWithMemory();
        $owner = $conversation->getOwner();
        \assert($owner instanceof User);
        $first = $this->memoryOf($conversation);

        $client->loginUser($owner);
        $this->api($client, 'GET', '/api/web/memory');

        self::assertSame($first, $this->storedSnapshot($conversation));
    }

    public function testAScheduledChannelFollowsTheMemoryOfTheDay(): void
    {
        $client = self::createClient();
        [$conversation, $theme] = $this->conversationWithMemory(scheduled: true);
        $this->memoryOf($conversation);

        $theme->writeSummaries('Climbs now.', 'Climbs now.');
        $this->em()->flush();

        self::assertStringContainsString('Climbs now.', $this->memoryOf($conversation));
        self::assertNull($this->storedSnapshot($conversation));
    }

    /**
     * @return array{Conversation, MemoryTheme}
     */
    private function conversationWithMemory(bool $scheduled = false): array
    {
        $owner = UserFactory::createOne();

        // the suite's tier that inlines memory is a public one: it reads public facts and summaries
        $theme = (new MemoryTheme())->setOwner($owner)->setName('Outdoors');
        $theme->addFact((new MemoryFact())->setContent('Hikes every weekend')->setPrivacy(PrivacyLevel::PUBLIC));
        $theme->writeSummaries('Hikes every weekend.', 'Hikes every weekend.');
        $this->em()->persist($theme);
        $this->em()->flush();

        $factory = $scheduled ? ConversationFactory::new()->scheduled() : ConversationFactory::new();

        return [$factory->create(['owner' => $owner, 'model' => 'fast']), $theme];
    }

    private function memoryOf(Conversation $conversation): string
    {
        self::getContainer()->get(ConversationContext::class)->set($conversation);
        $memories = self::getContainer()->get(UserMemoryProvider::class)->load(new Input('m', new MessageBag()));

        return [] === $memories ? '' : $memories[0]->getContent();
    }

    private function storedSnapshot(Conversation $conversation): ?string
    {
        $value = $this->em()->getConnection()->fetchOne('SELECT memory_snapshot FROM conversation WHERE id = ?', [$conversation->getId()]);

        return \is_string($value) ? $value : null;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
