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

namespace App\Ai\Round;

use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Schedule\ScheduledRunScope;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Tool\Tool;

/**
 * task_stay_silent and task_note_save exist only inside a scheduled run whose task asked for them:
 * silence for a task notified "only when relevant", the notebook for one that remembers. Anywhere
 * else they are withheld, so the tool block of a task's channel changes only when its settings do.
 *
 * Priority -67: after the final-round guard (-66), which may already have emptied the list.
 */
#[AsRoundProcessor(priority: -67)]
final readonly class ScheduledToolRoundProcessor implements RoundProcessorInterface
{
    public function __construct(private ScheduledRunScope $scope)
    {
    }

    public function process(Round $round): void
    {
        $withheld = [
            'task_stay_silent' => !$this->scope->allowsSilence(),
            'task_note_save' => !$this->scope->allowsNote(),
        ];

        $round->filterTools(static fn (Tool $tool): bool => !($withheld[$tool->getName()] ?? false));

        if (null === $this->scope->silentReason()) {
            return;
        }

        // staying silent ends the run. The block of tools is kept, so that last request is served from
        // the cache; a model that calls one anyway finds none left on the round after
        $this->calledAToolAfterStayingSilent($round) ? $round->withoutTools() : $round->forbidToolCalls();
    }

    private function calledAToolAfterStayingSilent(Round $round): bool
    {
        $silent = false;
        foreach ($round->getMessageBag()->getMessages() as $message) {
            if ($message instanceof ToolCallMessage && 'task_stay_silent' === $message->getToolCall()->getName()) {
                $silent = true;
            } elseif ($silent && $message instanceof AssistantMessage && $message->hasToolCalls()) {
                return true;
            }
        }

        return false;
    }
}
