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

namespace App\Tests\Ai;

use App\Ai\ChannelOrigin;
use App\Ai\CliOrigin;
use App\Ai\MessageSubmitter;
use App\Entity\ChannelThread;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\UserDevice;
use App\Enum\ConversationSurface;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Message\UserMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Covers editing the last user message — in particular the memory watermarks, whose rewind is
 * invisible in a diff and unreachable through the UI in normal use.
 */
#[ResetDatabase]
final class MessageSubmitterTest extends KernelTestCase
{
    private MessageSubmitter $submitter;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->submitter = self::getContainer()->get(MessageSubmitter::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testItRewritesTheMessageAndDropsTheAnswer(): void
    {
        [$conversation, $user] = $this->conversationWithTurn();

        self::assertTrue($this->submitter->replaceLastUserMessage((int) $conversation->getId(), null, 'corrected question'));

        // the earlier turn survives; only the answer to the edited row goes
        $rows = $this->messages($conversation);
        self::assertCount(2, $rows);
        self::assertSame('earlier turn', $rows[0]->getContent());
        self::assertSame('corrected question', $rows[1]->getContent());
        self::assertSame($user->getId(), $rows[1]->getId(), 'the row is edited in place, not recreated');
    }

    public function testItRedispatchesTheTurn(): void
    {
        [$conversation] = $this->conversationWithTurn();

        $this->submitter->replaceLastUserMessage((int) $conversation->getId(), null, 'corrected question');

        self::assertQueuedMessageCount(1, 'chat');
        $message = self::getQueuedMessages('chat')[0]->getMessage();
        self::assertInstanceOf(UserMessage::class, $message);
        self::assertSame('corrected question', $message->content);
    }

    public function testASummarizedWatermarkIsPulledBackBelowTheEditedRow(): void
    {
        [$conversation, $user, $first] = $this->conversationWithTurn();

        // the fold already swallowed the row being edited: past this watermark buildWindow()
        // replays nothing, so the correction would be invisible to the model
        $conversation->setSummarizedUntilId((int) $user->getId());
        $this->entityManager->flush();

        $this->submitter->replaceLastUserMessage((int) $conversation->getId(), null, 'corrected question');

        self::assertSame($first->getId(), $conversation->getSummarizedUntilId());
    }

    public function testAConsolidatedWatermarkIsPulledBackBelowTheEditedRow(): void
    {
        [$conversation, $user, $first] = $this->conversationWithTurn();

        $conversation->setConsolidatedUntilId((int) $user->getId());
        $this->entityManager->flush();

        $this->submitter->replaceLastUserMessage((int) $conversation->getId(), null, 'corrected question');

        self::assertSame($first->getId(), $conversation->getConsolidatedUntilId());
    }

    public function testAWatermarkAlreadyBehindTheEditedRowIsLeftAlone(): void
    {
        [$conversation, , $first] = $this->conversationWithTurn();

        $conversation->setSummarizedUntilId((int) $first->getId());
        $this->entityManager->flush();

        $this->submitter->replaceLastUserMessage((int) $conversation->getId(), null, 'corrected question');

        self::assertSame($first->getId(), $conversation->getSummarizedUntilId());
    }

    public function testTheEditedConversationDoesNotFlagItselfUnread(): void
    {
        [$conversation] = $this->conversationWithTurn();

        $this->submitter->replaceLastUserMessage((int) $conversation->getId(), null, 'corrected question');

        // markActivity() pushes lastActivityAt forward, so without the read mark the editor's own
        // conversation would light up its unread dot
        $this->entityManager->refresh($conversation);
        self::assertFalse($conversation->isUnread());
    }

    public function testAConversationWithNoUserMessageIsRefused(): void
    {
        $conversation = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'content' => 'hello?']);

        self::assertFalse($this->submitter->replaceLastUserMessage((int) $conversation->getId(), null, 'anything'));
    }

    public function testAConversationStartedFromAMessagingAppIsStoredWithItsThread(): void
    {
        $owner = UserFactory::createOne(['instructions' => 'Answer briefly.']);

        $conversation = $this->submitter->startConversation('Hello', $owner, channel: new ChannelOrigin(ConversationSurface::SHARED, 'fake', 'town-square:42', 2, 'post-9', "Léa\n[Martin]"));

        $this->entityManager->clear();
        $thread = $this->entityManager->getRepository(ChannelThread::class)->findOneBy(['conversation' => $conversation->getId()]);
        self::assertInstanceOf(ChannelThread::class, $thread);
        self::assertSame(['fake', 'town-square:42', 2, 'post-9'], [$thread->getChannel(), $thread->getThreadKey(), $thread->getGeneration(), $thread->getPlaceholderRef()]);
        self::assertFalse($thread->ref()->direct);
        $stored = $thread->getConversation();
        self::assertSame(ConversationSurface::SHARED, $stored->getSurface());
        self::assertSame('fake', $stored->getChannel());
        // the other people of the thread are not the ones who wrote the owner's instructions
        self::assertNull($stored->getUserInstructions());
        self::assertSame('Léa Martin', $this->messages($stored)[0]->getAuthorName());
    }

    public function testADirectMessageConversationKeepsTheOwnersInstructions(): void
    {
        $owner = UserFactory::createOne(['instructions' => 'Answer briefly.']);

        $conversation = $this->submitter->startConversation('Hello', $owner, channel: new ChannelOrigin(ConversationSurface::DIRECT, 'fake', 'dm-1'));

        self::assertSame('Answer briefly.', $conversation->getUserInstructions());
        self::assertNull($this->messages($conversation)[0]->getAuthorName());
    }

    public function testAMessagingAppConversationIsNeverTemporary(): void
    {
        $this->expectException(\LogicException::class);

        $this->submitter->startConversation('Hello', UserFactory::createOne(), temporary: true, channel: new ChannelOrigin(ConversationSurface::DIRECT, 'fake', 'dm-1'));
    }

    public function testOnlyTheTwoMessagingSurfacesAreAChannelOrigin(): void
    {
        $this->expectException(\LogicException::class);

        new ChannelOrigin(ConversationSurface::WEB, 'fake', 'dm-1');
    }

    public function testStartConversationSetsAProvisionalTitleFromTheFirstMessage(): void
    {
        $user = UserFactory::createOne();

        $conversation = $this->submitter->startConversation('How do I cook rice?', $user);

        self::assertSame('How do I cook rice?', $conversation->getTitle());
        self::assertTrue($conversation->isTitlePending());
    }

    public function testATemporaryConversationIsFlaggedBeforeItsTurnAndKeepsNoTitle(): void
    {
        $user = UserFactory::createOne();

        $conversation = $this->submitter->startConversation('How do I cook rice?', $user, temporary: true);

        self::assertTrue($conversation->isTemporary());
        self::assertNull($conversation->getTitle());
        self::assertFalse($conversation->isTitlePending());
    }

    public function testStartConversationTruncatesALongFirstMessageForTheProvisionalTitle(): void
    {
        $user = UserFactory::createOne();
        $content = "This is a fairly long user message about tomorrow's weather forecast in Paris and London";

        $conversation = $this->submitter->startConversation($content, $user);

        self::assertSame("This is a fairly long user message about tomorrow's weather…", $conversation->getTitle());
        self::assertTrue($conversation->isTitlePending());
    }

    public function testStartConversationWithNoUsableContentLeavesTheTitleUnset(): void
    {
        $user = UserFactory::createOne();

        $conversation = $this->submitter->startConversation('   ', $user);

        self::assertNull($conversation->getTitle());
        self::assertFalse($conversation->isTitlePending());
    }

    public function testAWebConversationFreezesTheOwnersInstructions(): void
    {
        $user = UserFactory::createOne(['instructions' => 'Answer briefly.']);
        $device = (new UserDevice())->setUser($user)->setName('MacBook')->setSlug('macbook')->setPlatform('darwin')->setTokenHash('h');
        $this->entityManager->persist($device);
        $this->entityManager->flush();

        $web = $this->submitter->startConversation('hello', $user);
        $cli = $this->submitter->startConversation('list the files', $user, cli: new CliOrigin($device, 'You are a terminal agent.', null));
        $user->setInstructions('Something else now.');

        self::assertSame('Answer briefly.', $web->getUserInstructions());
        self::assertNull($cli->getUserInstructions());
    }

    public function testAnInterviewIsFlaggedBeforeItsTurnAndIsStoredAsOne(): void
    {
        $user = UserFactory::createOne();

        $conversation = $this->submitter->startConversation("Let's get to know each other", $user, interview: true);

        self::assertTrue($conversation->isInterview());
        self::assertQueuedMessageCount(1, 'chat');
        self::assertFalse($this->submitter->startConversation('hello', $user)->isInterview());
        $this->entityManager->clear();
        self::assertTrue($this->entityManager->find(Conversation::class, $conversation->getId())?->isInterview());
    }

    public function testAnInterviewNeverFeedsATemporaryConversationNorTheCli(): void
    {
        $user = UserFactory::createOne();
        $device = (new UserDevice())->setUser($user)->setName('MacBook')->setSlug('macbook')->setPlatform('darwin')->setTokenHash('h');
        $this->entityManager->persist($device);
        $this->entityManager->flush();

        try {
            $this->submitter->startConversation('hello', $user, temporary: true, interview: true);
            self::fail('A temporary interview must be refused.');
        } catch (\LogicException) {
        }

        $this->expectException(\LogicException::class);
        $this->submitter->startConversation('hello', $user, cli: new CliOrigin($device, 'You are a terminal agent.', null), interview: true);
    }

    public function testAConversationStartedFromADeviceIsACliOneWithItsDeviceSetBeforeTheDispatch(): void
    {
        $user = UserFactory::createOne();
        $device = (new UserDevice())->setUser($user)->setName('MacBook')->setSlug('macbook')->setPlatform('darwin')->setTokenHash('h');
        $this->entityManager->persist($device);
        $this->entityManager->flush();

        $conversation = $this->submitter->startConversation('list the files', $user, cli: new CliOrigin($device, 'You are a terminal agent.', 'Use make test.'));

        self::assertSame(ConversationSurface::CLI, $conversation->getSurface());
        self::assertSame($device, $conversation->getDevice());
        self::assertSame('You are a terminal agent.', $conversation->getAgentPrompt());

        $this->entityManager->clear();
        $stored = $this->entityManager->find(Conversation::class, $conversation->getId());
        self::assertQueuedMessageCount(1, 'chat');
        self::assertInstanceOf(Conversation::class, $stored);
        self::assertSame(ConversationSurface::CLI, $stored->getSurface());
        self::assertSame($device->getId(), $stored->getDevice()?->getId());
        self::assertSame('Use make test.', $stored->getAgentContext());
    }

    public function testAConversationStartedWithoutADeviceIsAWebOne(): void
    {
        $conversation = $this->submitter->startConversation('hello', UserFactory::createOne());

        self::assertSame(ConversationSurface::WEB, $conversation->getSurface());
        self::assertNull($conversation->getDevice());
    }

    /**
     * A three-row conversation: an opening turn, then the user row under test and its answer.
     *
     * @return array{0: Conversation, 1: ChatMessage, 2: ChatMessage} conversation, edited row, the row before it
     */
    private function conversationWithTurn(): array
    {
        $conversation = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);

        $first = ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'content' => 'earlier turn']);
        $user = ChatMessageFactory::new()->user()->create(['conversation' => $conversation, 'content' => 'original question']);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'content' => 'the answer']);

        return [$conversation, $user, $first];
    }

    /**
     * @return list<ChatMessage>
     */
    private function messages(Conversation $conversation): array
    {
        return $this->entityManager->getRepository(ChatMessage::class)
            ->findBy(['conversation' => $conversation], ['id' => 'ASC']);
    }
}
