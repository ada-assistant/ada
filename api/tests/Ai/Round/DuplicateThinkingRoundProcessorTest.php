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

namespace App\Tests\Ai\Round;

use App\Ai\Round\DuplicateThinkingRoundProcessor;
use App\Ai\Round\Round;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;

final class DuplicateThinkingRoundProcessorTest extends TestCase
{
    public function testTheSecondCopyOfARepeatedTraceIsDropped(): void
    {
        $assistant = new AssistantMessage(new Thinking('plan'), new ToolCall('1', 'memory_read', []), new Thinking('plan'));
        $bag = new MessageBag(Message::forSystem('s'), Message::ofUser('hi'), $assistant);

        (new DuplicateThinkingRoundProcessor())->process(new Round('m', $bag));

        $replayed = $bag->getMessages()[2];
        self::assertInstanceOf(AssistantMessage::class, $replayed);
        self::assertCount(1, $replayed->getThinking());
        self::assertSame('plan', $replayed->getThinking()[0]->getContent());
        self::assertCount(1, $replayed->getToolCalls());
        self::assertCount(3, $bag->getMessages());
    }

    public function testDistinctTracesAndPlainMessagesAreLeftAlone(): void
    {
        $assistant = new AssistantMessage(new Thinking('one'), new Text('a'), new Thinking('two'));
        $bag = new MessageBag(Message::ofUser('hi'), $assistant, Message::ofAssistant('plain'));
        $before = $bag->getMessages();

        (new DuplicateThinkingRoundProcessor())->process(new Round('m', $bag));

        self::assertSame($before, $bag->getMessages());
    }
}
