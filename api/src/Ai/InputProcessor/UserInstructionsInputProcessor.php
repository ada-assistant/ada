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

// priority -51: between the skill catalog (-50) and the project (-52) — it changes less often than a project's sections
#[AsInputProcessor(priority: -51)]
final readonly class UserInstructionsInputProcessor extends AbstractSystemSectionInputProcessor
{
    public function __construct(
        private ConversationContext $conversationContext,
        private SubagentScope $scope,
    ) {
    }

    protected function sectionId(): string
    {
        return 'user_instructions';
    }

    protected function section(Input $input): ?string
    {
        $conversation = $this->conversationContext->get();
        if (null === $conversation || $conversation->isCli() || $conversation->isShared() || $this->scope->isActive()) {
            return null;
        }

        // a scheduled channel lives for months: it follows the owner's current instructions, like
        // memory; a chat keeps the ones it started with
        $instructions = trim((string) ($conversation->isScheduled() ? $conversation->getOwner()?->getInstructions() : $conversation->getUserInstructions()));

        return '' !== $instructions ? "# User Instructions\n\nThe user asked for this in every conversation:\n\n{$instructions}" : null;
    }
}
