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

use App\Ai\ConversationContext;
use App\Ai\Subagent\SubagentScope;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Records a skill_read on the conversation, so the tools that skill unlocks stay on the wire for
 * the rest of it.
 *
 * SkillScopedToolRoundProcessor derives the reads from the MessageBag, which only covers the turn
 * in progress — tool-call messages are not replayed by ConversationHistoryBuilder, so the toolset
 * dropped back to its always-on core on the next turn. That oscillation costs a full re-prefill on
 * a backend that caches an exact token prefix, and it buys nothing: the skill catalog already
 * tells the model to call a tool directly when it is already in its list.
 *
 * Listening on the toolbox event rather than doing it inside SkillReadTool keeps that tool a pure
 * function of its arguments, and gives access to the conversation the tool has no business knowing
 * about. No flush here: the end-of-turn one in ConversationRunner picks the change up.
 */
#[AsEventListener]
final readonly class SkillUnlockListener
{
    public function __construct(
        private ConversationContext $conversationContext,
        private SubagentScope $subagentScope,
    ) {
    }

    public function __invoke(ToolCallSucceeded $event): void
    {
        if ('skill_read' !== $event->getDefinition()->getName()) {
            return;
        }

        // a delegated sub-task runs against the parent's conversation but in its own context;
        // what it reads is its own business and must not grow the parent's toolset
        if ($this->subagentScope->isActive()) {
            return;
        }

        $skillId = $event->getArguments()['skill_id'] ?? null;
        if (!\is_string($skillId) || '' === $skillId) {
            return;
        }

        // not user-visible content: does not touch $lastActivityAt, so it cannot mark the
        // conversation unread. No flush here — the end-of-turn one in ConversationRunner picks
        // the change up.
        $this->conversationContext->get()?->unlockSkill($skillId);
    }
}
