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

use App\Ai\Tier\UtilityLlm;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\ScheduledTaskRun;
use App\Mercure\UserEventPublisher;
use App\Message\GenerateConversationTitle;
use App\MessageHandler\GenerateConversationTitleHandler;
use App\Repository\ConversationRepository;
use App\Schedule\TaskRunQuote;
use App\Tests\Double\RecordingLogger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class GenerateConversationTitleHandlerTest extends TestCase
{
    private static function makeConversation(int $id, ?string $title = null, bool $titlePending = false): Conversation
    {
        $conversation = new Conversation();
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, $id);

        if (null !== $title) {
            $conversation->setTitle($title);
        }
        $conversation->setTitlePending($titlePending);

        return $conversation;
    }

    private static function addMessage(Conversation $conversation, string $role, string $content): void
    {
        $message = new ChatMessage();
        $message->setRole($role);
        $message->setContent($content);
        $conversation->getMessages()->add($message);
    }

    private function buildHandler(
        ?Conversation $conversation,
        UtilityLlm $utilityLlm,
        ?UserEventPublisher $userEventPublisher = null,
        ?LoggerInterface $logger = null,
    ): GenerateConversationTitleHandler {
        $repo = $this->createStub(ConversationRepository::class);
        $repo->method('find')->willReturn($conversation);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('flush');

        $userEventPublisher ??= $this->createStub(UserEventPublisher::class);

        return new GenerateConversationTitleHandler($repo, $em, $utilityLlm, $userEventPublisher, $logger);
    }

    public function testGeneratesTitleFromFirstExchange(): void
    {
        $conversation = self::makeConversation(1);
        self::addMessage($conversation, 'user', 'How do I cook rice?');
        self::addMessage($conversation, 'assistant', 'Boil water, add rice…');

        $utilityLlm = $this->createMock(UtilityLlm::class);
        $utilityLlm->expects($this->once())
            ->method('invoke')
            ->willReturn('Cooking rice');

        $userEventPublisher = $this->createMock(UserEventPublisher::class);
        $userEventPublisher->expects($this->once())->method('conversationUpdated');

        $handler = $this->buildHandler($conversation, $utilityLlm, $userEventPublisher);
        $handler(new GenerateConversationTitle(1));

        $this->assertSame('Cooking rice', $conversation->getTitle());
    }

    public function testAQuotedTaskResultIsNotSentToTheTitleModel(): void
    {
        $conversation = self::makeConversation(1);
        $quoted = (new TaskRunQuote(new ScheduledTaskRun(), 'Price watch', new \DateTimeImmutable(), 'SECRET RESULT TEXT'))->appendTo('Why did it drop?');
        self::addMessage($conversation, 'user', $quoted);
        self::addMessage($conversation, 'assistant', 'Because of a sale.');

        $prompt = null;
        $utilityLlm = $this->createStub(UtilityLlm::class);
        $utilityLlm->method('invoke')->willReturnCallback(static function (string $p) use (&$prompt): string {
            $prompt = $p;

            return 'Price drop';
        });

        ($this->buildHandler($conversation, $utilityLlm))(new GenerateConversationTitle(1));

        $this->assertStringContainsString('Why did it drop?', (string) $prompt);
        $this->assertStringNotContainsString('SECRET RESULT TEXT', (string) $prompt);
    }

    public function testSkipsWhenAlreadyTitled(): void
    {
        // a final (non-pending) title, e.g. from a manual rename
        $conversation = self::makeConversation(1, 'Existing title');
        self::addMessage($conversation, 'user', 'Hi');

        $utilityLlm = $this->createMock(UtilityLlm::class);
        $utilityLlm->expects($this->never())->method('invoke');

        $handler = $this->buildHandler($conversation, $utilityLlm);
        $handler(new GenerateConversationTitle(1));

        $this->assertSame('Existing title', $conversation->getTitle());
    }

    public function testOverwritesPendingProvisionalTitleAndPublishes(): void
    {
        $conversation = self::makeConversation(1, 'Tell me a story about dragons', titlePending: true);
        self::addMessage($conversation, 'user', 'Tell me a story about dragons');
        self::addMessage($conversation, 'assistant', 'Once upon a time…');

        $utilityLlm = $this->createMock(UtilityLlm::class);
        $utilityLlm->expects($this->once())
            ->method('invoke')
            ->willReturn('Dragons bedtime story');

        $userEventPublisher = $this->createMock(UserEventPublisher::class);
        $userEventPublisher->expects($this->once())->method('conversationUpdated');

        $handler = $this->buildHandler($conversation, $utilityLlm, $userEventPublisher);
        $handler(new GenerateConversationTitle(1));

        $this->assertSame('Dragons bedtime story', $conversation->getTitle());
        $this->assertFalse($conversation->isTitlePending());
    }

    public function testKeepsPendingTitleWhenLlmFailsWithoutRepublishing(): void
    {
        // the provisional title (set by MessageSubmitter::startConversation()) already matches
        // what the handler's own fallback would derive from the same message
        $conversation = self::makeConversation(1, 'Tell me a story about dragons', titlePending: true);
        self::addMessage($conversation, 'user', 'Tell me a story about dragons');
        self::addMessage($conversation, 'assistant', 'Once upon a time…');

        $utilityLlm = $this->createStub(UtilityLlm::class);
        $utilityLlm->method('invoke')->willThrowException(new \RuntimeException('Mistral down'));

        $userEventPublisher = $this->createMock(UserEventPublisher::class);
        $userEventPublisher->expects($this->never())->method('conversationUpdated');

        $handler = $this->buildHandler($conversation, $utilityLlm, $userEventPublisher);
        $handler(new GenerateConversationTitle(1));

        $this->assertSame('Tell me a story about dragons', $conversation->getTitle());
        $this->assertFalse($conversation->isTitlePending());
    }

    public function testFallsBackToTruncatedUserMessageWhenLlmFails(): void
    {
        $conversation = self::makeConversation(1);
        self::addMessage($conversation, 'user', 'Tell me a story about dragons');
        self::addMessage($conversation, 'assistant', 'Once upon a time…');

        $utilityLlm = $this->createStub(UtilityLlm::class);
        $utilityLlm->method('invoke')->willThrowException(new \RuntimeException('Mistral down'));

        $handler = $this->buildHandler($conversation, $utilityLlm);
        $handler(new GenerateConversationTitle(1));

        $this->assertSame('Tell me a story about dragons', $conversation->getTitle());
    }

    public function testAFailingLlmIsLoggedWithItsException(): void
    {
        $conversation = self::makeConversation(1);
        self::addMessage($conversation, 'user', 'Tell me a story about dragons');

        $utilityLlm = $this->createStub(UtilityLlm::class);
        $utilityLlm->method('invoke')->willThrowException(new \RuntimeException('Mistral down'));
        $logger = new RecordingLogger();

        ($this->buildHandler($conversation, $utilityLlm, null, $logger))(new GenerateConversationTitle(1));

        $this->assertInstanceOf(\RuntimeException::class, $logger->records[0]['context']['exception']);
        $this->assertSame(1, $logger->records[0]['context']['conversation_id']);
    }

    public function testFallsBackToTruncatedUserMessageWhenLlmReturnsEmptyString(): void
    {
        // UtilityLlm::invoke() swallows failures and returns ''; must not persist that as-is
        $conversation = self::makeConversation(1);
        self::addMessage($conversation, 'user', 'Tell me a story about dragons');
        self::addMessage($conversation, 'assistant', 'Once upon a time…');

        $utilityLlm = $this->createStub(UtilityLlm::class);
        $utilityLlm->method('invoke')->willReturn('');

        $userEventPublisher = $this->createMock(UserEventPublisher::class);
        $userEventPublisher->expects($this->once())->method('conversationUpdated');

        $handler = $this->buildHandler($conversation, $utilityLlm, $userEventPublisher);
        $handler(new GenerateConversationTitle(1));

        $this->assertSame('Tell me a story about dragons', $conversation->getTitle());
    }

    public function testDoesNotTitleWhenNothingUsableIsAvailable(): void
    {
        $conversation = self::makeConversation(1);
        self::addMessage($conversation, 'user', '   ');

        $utilityLlm = $this->createStub(UtilityLlm::class);
        $utilityLlm->method('invoke')->willReturn('');

        $userEventPublisher = $this->createMock(UserEventPublisher::class);
        $userEventPublisher->expects($this->never())->method('conversationUpdated');

        $handler = $this->buildHandler($conversation, $utilityLlm, $userEventPublisher);
        $handler(new GenerateConversationTitle(1));

        $this->assertNull($conversation->getTitle());
    }

    public function testClearsPendingFlagWhenNothingUsableIsAvailable(): void
    {
        // title=null with pending=true cannot happen via MessageSubmitter (its provisional title
        // is only ever set alongside the flag) — exercised here purely to prove the flag doesn't
        // outlive a generation that produced nothing usable
        $conversation = self::makeConversation(1, null, titlePending: true);
        self::addMessage($conversation, 'user', '   ');

        $utilityLlm = $this->createStub(UtilityLlm::class);
        $utilityLlm->method('invoke')->willReturn('');

        $userEventPublisher = $this->createMock(UserEventPublisher::class);
        $userEventPublisher->expects($this->never())->method('conversationUpdated');

        $handler = $this->buildHandler($conversation, $utilityLlm, $userEventPublisher);
        $handler(new GenerateConversationTitle(1));

        $this->assertNull($conversation->getTitle());
        $this->assertFalse($conversation->isTitlePending());
    }

    public function testIgnoresUnknownConversation(): void
    {
        $utilityLlm = $this->createMock(UtilityLlm::class);
        $utilityLlm->expects($this->never())->method('invoke');

        $handler = $this->buildHandler(null, $utilityLlm);
        $handler(new GenerateConversationTitle(999));

        $this->addToAssertionCount(1);
    }

    public function testGeneratingATitleDoesNotMarkTheConversationUnread(): void
    {
        // setTitle() dirties the entity like any other write, but a title is not something the
        // user reads as new content — it must not move $lastActivityAt
        $conversation = self::makeConversation(1);
        self::addMessage($conversation, 'user', 'How do I cook rice?');
        self::addMessage($conversation, 'assistant', 'Boil water, add rice…');

        $before = $conversation->getLastActivityAt();

        $utilityLlm = $this->createStub(UtilityLlm::class);
        $utilityLlm->method('invoke')->willReturn('Cooking rice');

        $handler = $this->buildHandler($conversation, $utilityLlm);
        $handler(new GenerateConversationTitle(1));

        self::assertSame('Cooking rice', $conversation->getTitle());
        self::assertSame($before, $conversation->getLastActivityAt());
    }
}
