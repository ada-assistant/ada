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

namespace App\Tests\Double;

use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\TextResult;

/**
 * Deterministic test double for the AI agent.
 *
 * Streamed calls yield a fixed text delta (as a Progress('delta') update, the shape
 * Execution\Runner itself produces) followed by the terminal Result, so AssistantStreamer can
 * accumulate text and persist a deterministic assistant ChatMessage — without any real AI
 * platform call. Non-streaming calls (App\Ai\Subagent\SubagentRunner) skip straight to the
 * terminal Result.
 *
 * Used by FakeAgentFactory (wired in config/services.yaml when@test).
 */
final class FakeAgent implements AgentInterface
{
    public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
    {
        $streamed = true === ($options['stream'] ?? false);

        if (!$streamed) {
            return new Execution(static function (): \Generator {
                yield new Result(new TextResult('This is a fake AI response for testing.'));
            });
        }

        return new Execution(static function (): \Generator {
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('This is a fake AI response for testing.'));
            yield new Result(new TextResult('This is a fake AI response for testing.'));
        }, streamed: true);
    }

    public function getName(): string
    {
        return 'fake';
    }
}
