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

namespace App\Ai\InputProcessor;

use App\Ai\ConversationContext;
use App\Ai\Subagent\SubagentScope;
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;

// priority -56: right after the scheduled-task section (-55), so a delegated turn running inside
// a scheduled task reads its more specific instructions last
#[AsInputProcessor(priority: -56)]
final readonly class SubagentContextInputProcessor extends AbstractSystemSectionInputProcessor
{
    public function __construct(
        private SubagentScope $scope,
        private ConversationContext $conversationContext,
    ) {
    }

    protected function sectionId(): string
    {
        return 'subagent';
    }

    protected function section(Input $input): ?string
    {
        if (!$this->scope->isActive()) {
            return null;
        }

        if (true === $this->conversationContext->get()?->isCli()) {
            return $this->repositorySection();
        }

        return <<<TXT
            # Delegated Task Execution

            You are executing a sub-task delegated by the main assistant. Nobody is watching you
            in real time and there is no way to ask a clarifying question — work with the prompt
            you were given, and state any assumption you had to make.

            Your tools are **read-only** for this turn: you cannot ask for approval, send
            anything, notify the user, write to memory, or delegate further. If the task turns
            out to require one of those actions, do the research part and say in your report what
            remains to be done by the main assistant.

            Keep your tool use tight — you have a small budget of tool rounds, and once it runs
            out you must answer from what you already gathered.

            End with **one** complete, self-contained text report: it is the only thing handed
            back to the delegating assistant, which has seen none of your tool results. Include
            the findings themselves (not a summary of your process), the sources you used, and
            anything you could not determine.
            TXT;
    }

    private function repositorySection(): string
    {
        return <<<TXT
            # Delegated Task Execution

            You are exploring the user's project on behalf of the main assistant, which keeps its own
            context clean by not reading the files itself. Nobody is watching you in real time and there
            is no way to ask a clarifying question — work with the brief you were given, and state any
            assumption you had to make.

            Your tools are **read-only**: you can list, search and read files and run read-only shell
            commands, but you cannot modify anything, ask for approval, ask the user a question or
            delegate further. If the task requires a change, find what to change and say so in your report.

            You have a small budget of tool rounds. Make every independent lookup in the same round
            (several searches or reads at once), search before reading, and read only the parts of a
            file you need.

            End with **one** complete, self-contained text report: it is the only thing handed back,
            and the main assistant has seen none of your tool results. Give the findings themselves
            with `path:line` references, short excerpts only where they matter (never whole files), and
            anything you could not determine.
            TXT;
    }
}
