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

namespace App\Tests\Tool\Conversation;

use App\Ai\ConversationContext;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ConversationSurface;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Privacy\PrivacyPolicy;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Tool\Conversation\ConversationReadTool;
use App\Tool\Conversation\ConversationRecall;
use App\Tool\Conversation\ConversationSearchTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ConversationToolsTest extends KernelTestCase
{
    private User $owner;
    private Conversation $current;

    protected function setUp(): void
    {
        $this->owner = UserFactory::createOne();
        $this->current = ConversationFactory::createOne(['owner' => $this->owner, 'title' => 'Today']);
    }

    private function recall(string $privacy = 'private'): ConversationRecall
    {
        $context = new ConversationContext();
        $context->set($this->current);
        $tiers = new ConfiguredTiers(['default' => [
            'label' => 'Default', 'description' => '', 'platform' => 'p', 'model' => 'm',
            'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
            'privacy' => $privacy, 'inline_memory' => true, 'vision' => false,
        ]]);

        return new ConversationRecall(
            $context,
            new PrivacyPolicy($context, new SubagentScope(), $tiers),
            self::getContainer()->get(ConversationRepository::class),
            self::getContainer()->get(ChatMessageRepository::class),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function search(string $query = '', string $privacy = 'private'): array
    {
        return json_decode((new ConversationSearchTool($this->recall($privacy)))($query), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $id, int $page = 1, string $privacy = 'private'): array
    {
        return json_decode((new ConversationReadTool($this->recall($privacy)))($id, $page), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function conversation(string $title, string $said, array $extra = []): Conversation
    {
        $conversation = ConversationFactory::createOne(['owner' => $this->owner, 'title' => $title, ...$extra]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => $said]);

        return $conversation;
    }

    public function testASearchFindsAConversationByItsWordsAndShowsAnExtract(): void
    {
        $found = $this->conversation('Holidays', 'We could rent a cabin in Norway for the summer.');
        $this->conversation('Taxes', 'Nothing to see.');

        $results = $this->search('NORWAY')['conversations'];

        self::assertCount(1, $results);
        self::assertSame($found->getUuid()->toRfc4122(), $results[0]['id']);
        self::assertSame('Holidays', $results[0]['title']);
        self::assertStringContainsString('cabin in Norway', $results[0]['snippet']);
    }

    public function testAnEmptySearchListsTheRecentOnesAndNeverTheRunningConversation(): void
    {
        $this->conversation('Older', 'a');

        $results = $this->search()['conversations'];

        self::assertSame(['Older'], array_column($results, 'title'));
        self::assertNull($results[0]['snippet']);
    }

    public function testWhatIsNotTheOwnersOrNotAChatIsNeverFound(): void
    {
        $this->conversation('Mine', 'zebra');
        $this->conversation('Theirs', 'zebra', ['owner' => UserFactory::createOne()]);
        $this->conversation('Temporary', 'zebra', ['temporary' => true]);
        $this->conversation('Terminal', 'zebra', ['surface' => ConversationSurface::CLI]);
        $this->conversation('Shared', 'zebra', ['surface' => ConversationSurface::SHARED]);
        $this->conversation('Scheduled', 'zebra', ['type' => \App\Enum\ConversationType::SCHEDULED]);

        self::assertSame(['Mine'], array_column($this->search('zebra')['conversations'], 'title'));
    }

    public function testTheWildcardsOfTheQueryAreLiteral(): void
    {
        $this->conversation('Discount', 'It was 50% off.');
        $this->conversation('Other', 'It was 500 off.');

        self::assertSame(['Discount'], array_column($this->search('50%')['conversations'], 'title'));
        self::assertSame([], $this->search('5_0')['conversations']);
    }

    public function testAConversationIsReadInOrderAndAForeignOrUnknownIdLooksTheSame(): void
    {
        $mine = $this->conversation('Mine', 'first question');
        ChatMessageFactory::createOne(['conversation' => $mine, 'role' => 'assistant', 'content' => 'the answer']);
        $theirs = $this->conversation('Theirs', 'secret', ['owner' => UserFactory::createOne()]);

        $page = $this->read($mine->getUuid()->toRfc4122());

        self::assertSame('Mine', $page['title']);
        self::assertSame(1, $page['pages']);
        self::assertSame(['user', 'assistant'], array_column($page['messages'], 'role'));
        self::assertSame(['first question', 'the answer'], array_column($page['messages'], 'text'));

        $unknown = $this->read('0197c0a0-0000-7000-8000-000000000000');
        self::assertArrayHasKey('error', $unknown);
        self::assertSame($unknown, $this->read($theirs->getUuid()->toRfc4122()));
        self::assertSame($unknown, $this->read('not-a-uuid'));
        self::assertSame($unknown, $this->read($this->current->getUuid()->toRfc4122()));
    }

    public function testALongConversationComesInPages(): void
    {
        $long = ConversationFactory::createOne(['owner' => $this->owner, 'title' => 'Long']);
        for ($i = 1; $i <= 10; ++$i) {
            ChatMessageFactory::createOne(['conversation' => $long, 'content' => $i.str_repeat('x', 2_500)]);
        }
        $id = $long->getUuid()->toRfc4122();

        $first = $this->read($id);
        self::assertGreaterThan(1, $first['pages']);
        self::assertSame(1, $first['page']);
        // a message is cut at 2 000 characters
        self::assertLessThanOrEqual(2_001, mb_strlen($first['messages'][0]['text']));

        $last = $this->read($id, 99);
        self::assertSame($first['pages'], $last['page']);
        self::assertNotSame($first['messages'], $last['messages']);
    }

    public function testAPublicTierReadsNone(): void
    {
        $found = $this->conversation('Holidays', 'cabin');

        self::assertSame([], $this->search('cabin', 'public')['conversations']);
        self::assertArrayHasKey('note', $this->search('cabin', 'public'));
        self::assertArrayHasKey('error', $this->read($found->getUuid()->toRfc4122(), 1, 'public'));
    }
}
