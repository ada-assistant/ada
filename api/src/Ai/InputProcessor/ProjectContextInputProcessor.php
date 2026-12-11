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
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;

// priority -52: runs after memory (-40) and the skill catalog (-50), appending to the assembled system message
#[AsInputProcessor(priority: -52)]
final readonly class ProjectContextInputProcessor extends AbstractSystemSectionInputProcessor
{
    public function __construct(
        private ConversationContext $conversationContext,
    ) {
    }

    protected function sectionId(): string
    {
        return 'project';
    }

    protected function section(Input $input): ?string
    {
        $project = $this->conversationContext->get()?->getProject();
        if (null === $project) {
            return null;
        }

        $sections = [];

        $context = trim((string) $project->getContext());
        if ('' !== $context) {
            $sections[] = "# Project Context\n\n{$context}";
        }

        $instructions = trim((string) $project->getInstructions());
        if ('' !== $instructions) {
            $sections[] = "# Project Instructions\n\n{$instructions}";
        }

        return [] !== $sections ? implode("\n\n", $sections) : null;
    }
}
