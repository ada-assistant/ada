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

use App\Ai\Debug\PromptFingerprintCollector;
use App\Ai\Round\PromptFingerprintRoundProcessor;
use App\Ai\Round\Round;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\Tier;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class PromptFingerprintRoundProcessorTest extends TestCase
{
    public function testTheFirstRoundIsRecordedAndLaterRoundsAreIgnored(): void
    {
        $collector = new PromptFingerprintCollector();
        $processor = new PromptFingerprintRoundProcessor($collector, new SubagentScope());

        $processor->process(new Round('gpt', new MessageBag(Message::forSystem('# S'), Message::ofUser('Hi')), ['tools' => [self::tool('a')]]));
        // round two: the bag now carries a tool result, and a skill unlock added a tool
        $processor->process(new Round('gpt', new MessageBag(Message::forSystem('# S'), Message::ofUser('Hi'), Message::ofAssistant('…')), ['tools' => [self::tool('a'), self::tool('b')]]));

        $fingerprint = $collector->take();
        self::assertNotNull($fingerprint);
        self::assertSame(['a'], $fingerprint->toolNames);
        self::assertNull($collector->take());
    }

    public function testADelegatedSubtaskRoundIsNeverRecorded(): void
    {
        $collector = new PromptFingerprintCollector();
        $scope = new SubagentScope();
        $scope->enter(new Tier('sub', 'Sub', '', 'p', 'm', [], 1.0, false));

        try {
            (new PromptFingerprintRoundProcessor($collector, $scope))->process(new Round('gpt', new MessageBag(Message::forSystem('# S')), ['tools' => [self::tool('a')]]));
        } finally {
            $scope->leave();
        }

        self::assertFalse($collector->has());
    }

    public function testTheOptionsAreLeftUntouched(): void
    {
        $options = ['tools' => [self::tool('a')], 'tool_choice' => 'auto'];
        $round = new Round('gpt', new MessageBag(Message::forSystem('# S')), $options);

        (new PromptFingerprintRoundProcessor(new PromptFingerprintCollector(), new SubagentScope()))->process($round);

        self::assertSame($options, $round->getOptions());
    }

    private static function tool(string $name): Tool
    {
        return new Tool(new ExecutionReference('Acme\\'.$name), $name, 'Tool '.$name, null);
    }
}
