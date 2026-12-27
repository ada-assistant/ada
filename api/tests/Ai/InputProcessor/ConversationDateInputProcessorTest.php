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

namespace App\Tests\Ai\InputProcessor;

use App\Ai\ConversationContext;
use App\Ai\InputProcessor\ConversationDateInputProcessor;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ConversationSurface;
use App\Enum\ConversationType;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class ConversationDateInputProcessorTest extends TestCase
{
    public function testAConversationIsToldTheDayItStartedInItsOwnersTimezone(): void
    {
        // 23:30 UTC is already the next day in Paris
        $conversation = $this->conversation('2026-12-26 23:30:00')->setOwner((new User())->setTimezone('Europe/Paris'));

        $system = $this->systemFor($conversation);

        self::assertStringContainsString('# Today', $system);
        self::assertStringContainsString('started on Sunday 27 December 2026 (Europe/Paris)', $system);
        self::assertStringContainsString('`system_datetime`', $system);
    }

    public function testAnOwnerWithoutAUsableTimezoneReadsUtc(): void
    {
        self::assertStringContainsString('Saturday 26 December 2026 (UTC)', $this->systemFor($this->conversation('2026-12-26 23:30:00')));
        self::assertStringContainsString('(UTC)', $this->systemFor($this->conversation('2026-12-26 23:30:00')->setOwner((new User())->setTimezone('Nowhere/Land'))));
    }

    // the prefix of a conversation must not move from one turn to the next
    public function testTheSectionIsTheSameAtEveryTurn(): void
    {
        $conversation = $this->conversation('2026-12-26 10:00:00');

        self::assertSame($this->systemFor($conversation), $this->systemFor($conversation));
    }

    public function testACompactPromptATerminalAScheduledChannelAndASubTaskGetNoDate(): void
    {
        self::assertSame('Base prompt.', $this->systemFor($this->conversation('2026-12-26 10:00:00')->setModel('small')));
        self::assertSame('Base prompt.', $this->systemFor($this->conversation('2026-12-26 10:00:00')->setSurface(ConversationSurface::CLI)));
        self::assertSame('Base prompt.', $this->systemFor($this->conversation('2026-12-26 10:00:00')->setType(ConversationType::SCHEDULED)));
        self::assertSame('Base prompt.', $this->systemFor(new Conversation()));
        self::assertSame('Base prompt.', $this->systemFor(null));

        $scope = new SubagentScope();
        $scope->enter();
        self::assertSame('Base prompt.', $this->systemFor($this->conversation('2026-12-26 10:00:00'), $scope));
    }

    private function conversation(string $createdAt): Conversation
    {
        $conversation = new Conversation();
        new \ReflectionProperty($conversation, 'createdAt')->setValue($conversation, new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC')));

        return $conversation;
    }

    private function systemFor(?Conversation $conversation, ?SubagentScope $scope = null): string
    {
        $context = new ConversationContext();
        if (null !== $conversation) {
            $context->set($conversation);
        }
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        (new ConversationDateInputProcessor($context, $scope ?? new SubagentScope(), $this->tiers()))->processInput($input);

        return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
    }

    private function tiers(): ConfiguredTiers
    {
        $row = ['platform' => 'p', 'options' => [], 'reasoning' => null, 'privacy' => 'public', 'label' => 'x', 'description' => '', 'quota_multiplier' => 1.0, 'inline_memory' => true, 'vision' => false];

        return new ConfiguredTiers([
            'standard' => ['model' => 'big-1', 'is_default' => true] + $row,
            'small' => ['model' => 'small-1', 'is_default' => false, 'compact_prompt' => true] + $row,
        ]);
    }
}
