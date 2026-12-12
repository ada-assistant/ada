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
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// priority -53: with the other per-conversation sections, ahead of the scheduled task and the memory
#[AsInputProcessor(priority: -53)]
final readonly class InterviewInputProcessor extends AbstractSystemSectionInputProcessor
{
    public function __construct(
        private ConversationContext $conversationContext,
        private SubagentScope $scope,
        #[Autowire('%kernel.project_dir%/resources/prompt/interview.md')]
        private string $playbookPath,
    ) {
    }

    protected function sectionId(): string
    {
        return 'interview';
    }

    protected function section(Input $input): ?string
    {
        $conversation = $this->conversationContext->get();

        // fixed at creation, so the section is the same at every turn: the prefix stays cacheable
        if (null === $conversation || !$conversation->isInterview() || $conversation->isCli() || $this->scope->isActive()) {
            return null;
        }

        return trim((string) file_get_contents($this->playbookPath));
    }
}
