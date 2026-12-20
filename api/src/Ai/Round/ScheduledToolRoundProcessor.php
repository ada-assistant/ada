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
        $options = $round->getOptions();
        if (!isset($options['tools']) || [] === $options['tools']) {
            return;
        }

        // staying silent ends the run: with nothing left to call, a model that cannot stop calling tools has to stop
        if (null !== $this->scope->silentReason()) {
            unset($options['tools'], $options['tool_choice']);
            $round->setOptions($options);

            return;
        }

        $withheld = [
            'task_stay_silent' => !$this->scope->allowsSilence(),
            'task_note_save' => !$this->scope->allowsNote(),
        ];

        $options['tools'] = array_values(array_filter(
            $options['tools'],
            static fn (Tool $tool): bool => !($withheld[$tool->getName()] ?? false),
        ));

        $round->setOptions($options);
    }
}
