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

namespace App\Tests\Ai\History;

use App\Ai\History\ConversationHistoryBuilder;
use App\Ai\History\ToolRoundReplayPolicy;
use App\Ai\History\ToolRounds;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\MessageAttachment;
use App\Entity\User;
use App\Enum\AttachmentKind;
use App\Repository\ChatMessageRepository;
use App\Repository\MessageAttachmentRepository;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\ToolCallMessage;

final class ConversationHistoryBuilderTest extends TestCase
{
    private static function makeMessage(Conversation $conversation, Role $role, string $content): ChatMessage
    {
        return (new ChatMessage())
            ->setConversation($conversation)
            ->setRole($role->value)
            ->setContent($content);
    }

    private function builderReturning(ChatMessage ...$messages): ConversationHistoryBuilder
    {
        return $this->builderWithAttachments([], ...$messages);
    }

    private function builderWithPolicy(ToolRoundReplayPolicy $policy, ChatMessage ...$messages): ConversationHistoryBuilder
    {
        $repository = $this->createStub(ChatMessageRepository::class);
        $repository->method('findNonErrorAfterId')->willReturn($messages);
        $attachments = $this->createStub(MessageAttachmentRepository::class);
        $attachments->method('findByMessages')->willReturn([]);

        return new ConversationHistoryBuilder($repository, $attachments, $policy);
    }

    /**
     * @param array<int, list<MessageAttachment>> $byMessage
     */
    private function builderWithAttachments(array $byMessage, ChatMessage ...$messages): ConversationHistoryBuilder
    {
        $repository = $this->createStub(ChatMessageRepository::class);
        $repository->method('findNonErrorAfterId')->willReturn($messages);

        $attachments = $this->createStub(MessageAttachmentRepository::class);
        $attachments->method('findByMessages')->willReturn($byMessage);

        return new ConversationHistoryBuilder($repository, $attachments);
    }

    public function testAnAnswerIsReplayedWithTheToolRoundsItWasBuiltOn(): void
    {
        $conversation = new Conversation();
        $rounds = ToolRounds::encode([['calls' => [['id' => 'c1', 'name' => 'web_fetch', 'arguments' => ['url' => 'https://example.org']]], 'results' => [['id' => 'c1', 'content' => 'The page.']]]], $sources = [['index' => 1, 'reference' => 'https://example.org', 'name' => 'Example', 'host' => 'example.org']]);
        $rows = [
            self::makeMessage($conversation, Role::User, 'Read this page'),
            self::makeMessage($conversation, Role::Assistant, 'It says…')->setToolRounds($rounds),
            self::makeMessage($conversation, Role::User, 'And its second paragraph?'),
        ];
        $allowing = $this->createStub(ToolRoundReplayPolicy::class);
        $allowing->method('allows')->willReturn(true);
        $refusing = $this->createStub(ToolRoundReplayPolicy::class);
        $refusing->method('allows')->willReturn(false);

        $history = $this->builderWithPolicy($allowing, ...$rows)->buildWindow($conversation);

        self::assertSame([Role::User, Role::Assistant, Role::ToolCall, Role::Assistant], array_map(static fn (MessageInterface $m): Role => $m->getRole(), $history));
        self::assertInstanceOf(AssistantMessage::class, $history[1]);
        self::assertSame('web_fetch', $history[1]->getToolCalls()[0]->getName());
        self::assertInstanceOf(ToolCallMessage::class, $history[2]);
        self::assertSame('The page.', $history[2]->asText());
        self::assertInstanceOf(AssistantMessage::class, $history[3]);
        self::assertSame('It says…', $history[3]->asText());
        self::assertSame($sources, ToolRounds::replayedSources(new MessageBag(...$history)));

        // refused, or no policy at all: the text alone, as before
        foreach ([$this->builderWithPolicy($refusing, ...$rows), $this->builderReturning(...$rows)] as $builder) {
            self::assertSame([Role::User, Role::Assistant], array_map(static fn (MessageInterface $m): Role => $m->getRole(), $builder->buildWindow($conversation)));
        }
    }

    // a tool result without the call before it makes the provider refuse the request
    public function testALeadingAnswerIsDroppedWithItsToolRounds(): void
    {
        $conversation = new Conversation();
        $rounds = ToolRounds::encode([['calls' => [['id' => 'c1', 'name' => 'web_fetch', 'arguments' => []]], 'results' => [['id' => 'c1', 'content' => 'The page.']]]]);
        $policy = $this->createStub(ToolRoundReplayPolicy::class);
        $policy->method('allows')->willReturn(true);

        $history = $this->builderWithPolicy(
            $policy,
            self::makeMessage($conversation, Role::Assistant, 'Left over from the folded part')->setToolRounds($rounds),
            self::makeMessage($conversation, Role::User, 'Next'),
            self::makeMessage($conversation, Role::Assistant, 'Answer'),
            self::makeMessage($conversation, Role::User, 'current turn'),
        )->buildWindow($conversation);

        self::assertSame([Role::User, Role::Assistant], array_map(static fn (MessageInterface $m): Role => $m->getRole(), $history));
    }

    public function testAnAuthoredMessageIsReplayedWithItsAuthor(): void
    {
        $conversation = new Conversation();
        $history = $this->builderReturning(
            self::makeMessage($conversation, Role::User, 'Which release is live?')->setAuthorName('Léa Martin'),
            self::makeMessage($conversation, Role::Assistant, '2.4'),
            self::makeMessage($conversation, Role::User, 'And the next one?'),
            self::makeMessage($conversation, Role::Assistant, '2.5'),
            self::makeMessage($conversation, Role::User, 'current turn'),
        )->buildWindow($conversation);

        $text = static function (object $message): string {
            $part = $message->getContent()[0];
            self::assertInstanceOf(Text::class, $part);

            return $part->getText();
        };
        self::assertSame('[Léa Martin] Which release is live?', $text($history[0]));
        self::assertSame('And the next one?', $text($history[2]));
    }

    public function testSkipsEmptyAssistantTurns(): void
    {
        // a reasoning-only turn (no visible answer, see AssistantStreamer) is persisted with
        // empty content; replaying it as an assistant message breaks strict providers
        // ("Invalid assistant message: content=None"), so it must not reach the model at all.
        $conversation = new Conversation();
        $builder = $this->builderReturning(
            self::makeMessage($conversation, Role::User, 'Bonjour'),
            self::makeMessage($conversation, Role::Assistant, ''),
            self::makeMessage($conversation, Role::User, 'Encore une question'),
        );

        $messages = $builder->buildWindow($conversation);

        self::assertCount(1, $messages);
        self::assertSame(Role::User, $messages[0]->getRole());
    }

    public function testKeepsNonEmptyAssistantTurns(): void
    {
        $conversation = new Conversation();
        $builder = $this->builderReturning(
            self::makeMessage($conversation, Role::User, 'Bonjour'),
            self::makeMessage($conversation, Role::Assistant, 'Bonjour ! Comment puis-je vous aider ?'),
            self::makeMessage($conversation, Role::User, 'Encore une question'),
        );

        $messages = $builder->buildWindow($conversation);

        self::assertCount(2, $messages);
        self::assertSame(Role::User, $messages[0]->getRole());
        self::assertSame(Role::Assistant, $messages[1]->getRole());
    }

    public function testStripsTrailingUserMessageAndLeadingAssistantRow(): void
    {
        $conversation = new Conversation();
        $builder = $this->builderReturning(
            self::makeMessage($conversation, Role::Assistant, 'Leftover from a summarized turn'),
            self::makeMessage($conversation, Role::User, 'Bonjour'),
            self::makeMessage($conversation, Role::Assistant, 'Bonjour !'),
            self::makeMessage($conversation, Role::User, 'The current turn, re-appended by the caller'),
        );

        $messages = $builder->buildWindow($conversation);

        self::assertCount(2, $messages);
        self::assertSame(Role::User, $messages[0]->getRole());
        self::assertSame(Role::Assistant, $messages[1]->getRole());
    }

    public function testAnOlderDocumentIsReplayedAsTextButAnImageIsNot(): void
    {
        $conversation = new Conversation();
        $user = new User();
        $question = self::makeMessage($conversation, Role::User, 'Summarize these');
        (new \ReflectionProperty(ChatMessage::class, 'id'))->setValue($question, 7);
        $pdf = (new MessageAttachment($user, $question, AttachmentKind::Document, 'application/pdf', 10, 'report.pdf'))->setExtraction('Revenue is up.', false);
        $image = new MessageAttachment($user, $question, AttachmentKind::Image, 'image/png', 10, 'chart.png');

        $messages = $this->builderWithAttachments(
            [7 => [$pdf, $image]],
            $question,
            self::makeMessage($conversation, Role::Assistant, 'Revenue is up.'),
            self::makeMessage($conversation, Role::User, 'The current turn'),
        )->buildWindow($conversation);

        $content = $messages[0]->getContent();
        self::assertCount(1, $content);
        self::assertInstanceOf(Text::class, $content[0]);
        self::assertSame("Summarize these\n\n--- Attached file: report.pdf ---\nRevenue is up.\n--- End of attached file: report.pdf ---", $content[0]->getText());
    }
}
