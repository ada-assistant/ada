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

namespace App\Tests\MessageHandler;

use App\Ai\ChannelOrigin;
use App\Ai\Event\ConversationTurnEnded;
use App\Ai\Event\ToolApprovalRequested;
use App\Ai\Event\ToolApprovalResolved;
use App\Ai\MessageSubmitter;
use App\Channel\ApprovalButtonToken;
use App\Channel\ApprovalView;
use App\Channel\ChannelCapabilities;
use App\Channel\ChannelProgressRelay;
use App\Entity\ChannelMessageRef;
use App\Entity\ChannelThread;
use App\Entity\Conversation;
use App\Enum\ApprovalStatus;
use App\Enum\ConversationSurface;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\ToolApprovalRequestFactory;
use App\Factory\UserFactory;
use App\Mercure\ConversationEventPublisher;
use App\Message\ChannelApprovalAnswered;
use App\Message\ChannelApprovalAsked;
use App\Message\ChannelPrivateNotice;
use App\Message\ChannelReplyProgress;
use App\Message\ChannelTurnOutcome;
use App\Message\ChannelWorking;
use App\MessageHandler\ChannelOutboundHandler;
use App\MessageHandler\ChannelWorkingHandler;
use App\Tests\Double\FakeChannel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ChannelOutboundHandlerTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        FakeChannel::reset();
    }

    public function testTheAnswerReplacesThePlaceholderAndTheThreadIsFreeAgain(): void
    {
        $conversation = $this->held(placeholder: 'reply-1');
        $answer = ChatMessageFactory::createOne(['conversation' => $conversation, 'role' => 'assistant', 'content' => 'It is **sunny**.']);

        $this->handler()->turnOutcome(new ChannelTurnOutcome((int) $conversation->getId(), $answer->getId()));

        $finished = FakeChannel::callsTo('finishReply');
        self::assertCount(1, $finished);
        self::assertSame('dm-1', $finished[0][1]->key);
        self::assertTrue($finished[0][1]->direct);
        self::assertSame('reply-1', $finished[0][2]);
        self::assertSame(['It is **sunny**.'], $finished[0][3]);

        $thread = $this->threadOf($conversation);
        self::assertNull($thread->getPlaceholderRef());
        self::assertFalse($thread->isTurnRunning());
        self::assertFalse($this->reloaded($conversation)->isUnread(), 'answered where the owner reads it');
    }

    public function testCitationsAreLinkedAndALongAnswerIsSentInSeveralMessages(): void
    {
        $conversation = $this->held();
        $answer = ChatMessageFactory::createOne([
            'conversation' => $conversation,
            'role' => 'assistant',
            'content' => 'It shipped [1]. '.str_repeat('More detail follows here. ', 20),
            'sources' => [['name' => 'Notes', 'reference' => 'https://example.com/notes', 'snippet' => '', 'index' => 1]],
        ]);

        $this->handler()->turnOutcome(new ChannelTurnOutcome((int) $conversation->getId(), $answer->getId()));

        $chunks = FakeChannel::callsTo('finishReply')[0][3];
        self::assertGreaterThan(1, \count($chunks));
        self::assertStringContainsString('[[1]](https://example.com/notes)', $chunks[0]);
        self::assertStringContainsString('1. [Notes](https://example.com/notes)', $chunks[array_key_last($chunks)]);
    }

    public function testATurnThatFailedSaysItsError(): void
    {
        $conversation = $this->held();
        ChatMessageFactory::createOne(['conversation' => $conversation, 'role' => 'assistant', 'content' => 'The model is overloaded.', 'error' => true]);

        $this->handler()->turnOutcome(new ChannelTurnOutcome((int) $conversation->getId()));

        self::assertSame(['The model is overloaded.'], FakeChannel::callsTo('finishReply')[0][3]);
        self::assertFalse($this->threadOf($conversation)->isTurnRunning());
    }

    public function testATurnWaitingForAnApprovalSaysSoInTheOwnersLanguage(): void
    {
        $conversation = $this->held(locale: 'fr');
        ToolApprovalRequestFactory::createOne(['conversation' => $conversation, 'status' => ApprovalStatus::PENDING]);

        $this->handler()->turnOutcome(new ChannelTurnOutcome((int) $conversation->getId()));

        self::assertSame(['J’ai besoin de votre accord pour continuer.'], FakeChannel::callsTo('finishReply')[0][3]);
    }

    public function testATurnThatLeftNothingVisibleStillAnswers(): void
    {
        $conversation = $this->held();

        $this->handler()->turnOutcome(new ChannelTurnOutcome((int) $conversation->getId()));

        self::assertSame(['I have no answer for this. Could you ask again?'], FakeChannel::callsTo('finishReply')[0][3]);
    }

    public function testAnAnswerOfAnotherConversationIsNeverSent(): void
    {
        $conversation = $this->held();
        $foreign = ChatMessageFactory::createOne(['conversation' => ConversationFactory::createOne(), 'role' => 'assistant', 'content' => 'Somebody else\'s answer']);

        $this->handler()->turnOutcome(new ChannelTurnOutcome((int) $conversation->getId(), $foreign->getId()));

        self::assertSame(['I have no answer for this. Could you ask again?'], FakeChannel::callsTo('finishReply')[0][3]);
    }

    public function testAWebConversationSendsNothingAnywhere(): void
    {
        $conversation = ConversationFactory::createOne();
        $answer = ChatMessageFactory::createOne(['conversation' => $conversation, 'role' => 'assistant', 'content' => 'Hi']);

        $this->handler()->turnOutcome(new ChannelTurnOutcome((int) $conversation->getId(), $answer->getId()));

        self::assertSame([], FakeChannel::$calls);
    }

    public function testAPlatformAskingToSlowDownGetsTheAnswerLaterAndKeepsItsPlaceholder(): void
    {
        $conversation = $this->held(placeholder: 'reply-1');
        $answer = ChatMessageFactory::createOne(['conversation' => $conversation, 'role' => 'assistant', 'content' => 'Hi']);
        FakeChannel::$rateLimitedFor = 3;
        $message = new ChannelTurnOutcome((int) $conversation->getId(), $answer->getId());

        $this->handler()->turnOutcome($message);

        self::assertSame([['message' => $message, 'delay' => 3000]], $this->queued(ChannelTurnOutcome::class));
        self::assertSame('reply-1', $this->threadOf($conversation)->getPlaceholderRef());
    }

    public function testAnApprovalIsAskedWithButtonsOnlyItsOwnValuesAnswer(): void
    {
        $conversation = $this->held();
        $approval = ToolApprovalRequestFactory::createOne(['conversation' => $conversation, 'status' => ApprovalStatus::PENDING, 'toolLabel' => 'tool.activity.schedule_delete', 'argumentsSummary' => 'id: 4']);

        $this->handler()->approvalAsked(new ChannelApprovalAsked((int) $approval->getId()));

        $asked = FakeChannel::callsTo('askApproval');
        self::assertCount(1, $asked);
        $view = $asked[0][2];
        self::assertInstanceOf(ApprovalView::class, $view);
        self::assertSame('Approval required', $view->question);
        self::assertStringEndsWith("\nid: 4", $view->summary);
        self::assertSame(['Allow', 'Deny'], [$view->allowLabel, $view->denyLabel]);
        self::assertNull($view->outcome);
        $tokens = self::getContainer()->get(ApprovalButtonToken::class);
        self::assertSame(['approvalId' => $approval->getId(), 'allow' => true], $tokens->read($view->allowData));
        self::assertSame(['approvalId' => $approval->getId(), 'allow' => false], $tokens->read($view->denyData));

        $ref = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ChannelMessageRef::class)->findOneBy(['approval' => $approval->getId()]);
        self::assertInstanceOf(ChannelMessageRef::class, $ref);
        self::assertSame('approval-1', $ref->getExternalRef());
    }

    public function testAnAnsweredApprovalLosesItsButtonsOnce(): void
    {
        $conversation = $this->held();
        $approval = ToolApprovalRequestFactory::createOne(['conversation' => $conversation, 'status' => ApprovalStatus::PENDING]);
        $this->handler()->approvalAsked(new ChannelApprovalAsked((int) $approval->getId()));

        $this->handler()->approvalAnswered(new ChannelApprovalAnswered((int) $approval->getId(), false));
        $this->handler()->approvalAnswered(new ChannelApprovalAnswered((int) $approval->getId(), false));

        $resolved = FakeChannel::callsTo('resolveApproval');
        self::assertCount(1, $resolved);
        self::assertSame('approval-1', $resolved[0][2]);
        self::assertSame('Denied', $resolved[0][3]->outcome);
    }

    public function testAPrivateNoticeGoesToThatAccountAlone(): void
    {
        $this->handler()->privateNotice(new ChannelPrivateNotice(FakeChannel::NAME, 'u1', 'Your account is linked.'));
        $this->handler()->privateNotice(new ChannelPrivateNotice('gone-app', 'u1', 'Nobody hears this.'));

        $sent = FakeChannel::callsTo('sendPrivately');
        self::assertCount(1, $sent);
        self::assertSame(['u1', 'Your account is linked.'], [$sent[0][1]->id, $sent[0][2]]);
    }

    public function testWhatHappensInAMessagingAppConversationIsQueuedNotSent(): void
    {
        $conversation = $this->held();
        $approval = ToolApprovalRequestFactory::createOne(['conversation' => $conversation]);
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);

        $dispatcher->dispatch(new ConversationTurnEnded((int) $conversation->getId(), 12));
        $dispatcher->dispatch(new ToolApprovalRequested((int) $approval->getId(), (int) $conversation->getId()));
        $dispatcher->dispatch(new ToolApprovalResolved((int) $approval->getId(), (int) $conversation->getId(), true));

        self::assertSame([], FakeChannel::$calls);
        self::assertEquals(new ChannelTurnOutcome((int) $conversation->getId(), 12), $this->queued(ChannelTurnOutcome::class)[0]['message']);
        self::assertEquals(new ChannelApprovalAsked((int) $approval->getId()), $this->queued(ChannelApprovalAsked::class)[0]['message']);
        self::assertEquals(new ChannelApprovalAnswered((int) $approval->getId(), true), $this->queued(ChannelApprovalAnswered::class)[0]['message']);
    }

    public function testAWebConversationQueuesNothingForAnyApp(): void
    {
        $conversation = ConversationFactory::createOne();

        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new ConversationTurnEnded((int) $conversation->getId(), 12));

        self::assertSame([], self::getContainer()->get('messenger.transport.channels')->getSent());
    }

    public function testTheWorkingIndicatorIsKeptAliveOnlyWhileTheTurnRuns(): void
    {
        FakeChannel::$capabilities = new ChannelCapabilities(maxLength: 200, workingIndicatorTtl: 4);
        $conversation = $this->held();
        $handler = self::getContainer()->get(ChannelWorkingHandler::class);

        $handler(new ChannelWorking((int) $conversation->getId()));

        self::assertCount(1, FakeChannel::callsTo('indicateWorking'));
        self::assertEquals([['message' => new ChannelWorking((int) $conversation->getId(), 1), 'delay' => 4000]], $this->queued(ChannelWorking::class));

        $this->threadOf($conversation)->endTurn();
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $handler(new ChannelWorking((int) $conversation->getId(), 1));

        self::assertCount(1, FakeChannel::callsTo('indicateWorking'));
        self::assertCount(1, $this->queued(ChannelWorking::class));
    }

    public function testAnAnswerBeingWrittenIsQueuedForItsThreadAFewTimesATurnNotAtEveryToken(): void
    {
        $conversation = $this->held(placeholder: 'reply-1');
        $id = (int) $conversation->getId();
        $ownerId = (int) $conversation->getOwner()?->getId();
        $publisher = self::getContainer()->get(ConversationEventPublisher::class);
        $clock = self::mockTime();

        $publisher->startAssistantStream($ownerId, $id, 's1', '', 'web_search');
        $publisher->updateAssistantStream($ownerId, $id, 's1', 'It');
        $publisher->updateAssistantStream($ownerId, $id, 's1', 'It is');
        $clock->sleep(ChannelProgressRelay::INTERVAL_SECONDS);
        $publisher->updateAssistantStream($ownerId, $id, 's1', 'It is sunny');
        $publisher->updateAssistantStream($ownerId, $id, 's1', 'It is sunny.', true);

        $queued = array_column($this->queued(ChannelReplyProgress::class), 'message');
        self::assertSame([['', 'Searching the web'], ['It is sunny', null]], array_map(static fn (ChannelReplyProgress $m): array => [$m->text, $m->toolLabel], $queued));
        self::assertSame([], FakeChannel::$calls, 'a chat worker never writes to a platform');

        $this->handler()->progress($queued[0]);
        $this->handler()->progress($queued[1]);

        self::assertSame([['reply-1', '_Searching the web…_'], ['reply-1', 'It is sunny …']], array_map(static fn (array $c): array => [$c[2], $c[3]], FakeChannel::callsTo('updateReply')));
    }

    public function testAThreadWithNothingToEditAndAWebConversationFollowNothing(): void
    {
        $publisher = self::getContainer()->get(ConversationEventPublisher::class);
        $held = $this->held();
        $web = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);

        $publisher->updateAssistantStream((int) $held->getOwner()?->getId(), (int) $held->getId(), 's1', 'It is sunny');
        $publisher->updateAssistantStream((int) $web->getOwner()?->getId(), (int) $web->getId(), 's2', 'It is sunny');

        self::assertSame([], $this->queued(ChannelReplyProgress::class));
    }

    public function testProgressThatComesTooLateIsNotShown(): void
    {
        $conversation = $this->held(placeholder: 'reply-1');
        $id = (int) $conversation->getId();
        $now = self::getContainer()->get(ClockInterface::class)->now()->getTimestamp();

        // it waited in the queue behind something slow
        $this->handler()->progress(new ChannelReplyProgress($id, 'Old', null, $now - 60));
        // the platform asks to slow down, or fails: the answer itself is not at stake
        FakeChannel::$rateLimitedFor = 30;
        $this->handler()->progress(new ChannelReplyProgress($id, 'Skipped', null, $now));
        // the turn is over and its answer delivered
        $this->handler()->turnOutcome(new ChannelTurnOutcome($id));
        $this->handler()->progress(new ChannelReplyProgress($id, 'After the end', null, $now));

        self::assertSame([], FakeChannel::callsTo('updateReply'));
        self::assertSame([], $this->queued(ChannelReplyProgress::class));
    }

    private function handler(): ChannelOutboundHandler
    {
        return self::getContainer()->get(ChannelOutboundHandler::class);
    }

    // a conversation of the fake app whose first turn is running
    private function held(?string $placeholder = null, string $locale = 'en'): Conversation
    {
        $owner = UserFactory::createOne(['locale' => $locale]);

        return self::getContainer()->get(MessageSubmitter::class)->startConversation('Hello', $owner, channel: new ChannelOrigin(ConversationSurface::DIRECT, FakeChannel::NAME, 'dm-1', placeholderRef: $placeholder));
    }

    private function threadOf(Conversation $conversation): ChannelThread
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $thread = $em->getRepository(ChannelThread::class)->findOneBy(['conversation' => $conversation->getId()]);
        self::assertInstanceOf(ChannelThread::class, $thread);
        $em->refresh($thread);

        return $thread;
    }

    private function reloaded(Conversation $conversation): Conversation
    {
        self::getContainer()->get(EntityManagerInterface::class)->refresh($conversation);

        return $conversation;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<array{message: T, delay: int|null}>
     */
    private function queued(string $class): array
    {
        $found = [];
        foreach (self::getContainer()->get('messenger.transport.channels')->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof $class) {
                $found[] = ['message' => $envelope->getMessage(), 'delay' => $envelope->last(DelayStamp::class)?->getDelay()];
            }
        }

        return $found;
    }
}
