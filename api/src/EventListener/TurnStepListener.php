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

namespace App\EventListener;

use App\Ai\Streaming\RunningTurnStore;
use App\Ai\Streaming\StepDetailSummarizer;
use App\Ai\Streaming\TurnStepCollector;
use App\Ai\Subagent\SubagentScope;
use App\Mercure\ConversationEventPublisher;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

// the toolbox events fire inside the stream generator, so the steps are pushed as they change
// instead of waiting for the next text delta. delegate_task enters the sub-task scope inside its own call and
// leaves it before returning: a call seen while the scope is active is the sub-task's, under that step
final readonly class TurnStepListener
{
    public function __construct(
        private TurnStepCollector $collector,
        private StepDetailSummarizer $summarizer,
        private ConversationEventPublisher $publisher,
        private SubagentScope $subagentScope,
        private RunningTurnStore $runningTurns,
    ) {
    }

    #[AsEventListener]
    public function onResolved(ToolCallArgumentsResolved $event): void
    {
        if (!$this->collector->isActive()) {
            return;
        }

        $arguments = $event->getArguments();
        $this->collector->open($event->getDefinition()->getName(), $this->summarizer->summarize($arguments), $this->subagentScope->isActive(), $this->summarizer->arguments($arguments));
        $this->publish();
    }

    #[AsEventListener]
    public function onSucceeded(ToolCallSucceeded $event): void
    {
        $this->finish(true);
    }

    #[AsEventListener]
    public function onFailed(ToolCallFailed $event): void
    {
        $this->finish(false);
    }

    private function finish(bool $ok): void
    {
        if (!$this->collector->isActive()) {
            return;
        }

        $this->collector->close($ok, $this->subagentScope->isActive());
        $this->publish();
    }

    private function publish(): void
    {
        $userId = $this->collector->userId();
        $conversationId = $this->collector->conversationId();
        $streamId = $this->collector->streamId();
        if (null === $userId || null === $conversationId || null === $streamId) {
            return;
        }

        $this->publisher->publishSteps($userId, $conversationId, $streamId, $this->collector->steps());
        $this->runningTurns->save($conversationId, $streamId, $this->collector->steps());
    }
}
