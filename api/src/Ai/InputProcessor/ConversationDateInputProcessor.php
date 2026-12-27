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
use App\Ai\Tier\ConfiguredTiers;
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;

/**
 * The day the conversation started, so the model does not reason from the year of its training.
 * Not a clock: the date is the conversation's own creation day, the same bytes at every turn.
 *
 * Priority -57: after everything conversations share (prompt, skills, instructions), which a
 * warmed prefix cache keeps, and right before the memory.
 */
#[AsInputProcessor(priority: -57)]
final readonly class ConversationDateInputProcessor extends AbstractSystemSectionInputProcessor
{
    public function __construct(
        private ConversationContext $conversationContext,
        private SubagentScope $scope,
        private ConfiguredTiers $tiers,
    ) {
    }

    protected function sectionId(): string
    {
        return 'date';
    }

    protected function section(Input $input): ?string
    {
        $conversation = $this->conversationContext->get();
        $startedAt = $conversation?->getCreatedAt();

        // a terminal has the date in its session block, a scheduled channel lives for months
        if (null === $conversation || null === $startedAt || $conversation->isCli() || $conversation->isScheduled() || $this->scope->isActive()) {
            return null;
        }

        // a compact prompt stays the same for every conversation: its model asks the tool
        if ($this->tiers->resolveFor($conversation)->compactPrompt) {
            return null;
        }

        try {
            $zone = new \DateTimeZone($conversation->getOwner()?->getTimezone() ?? 'UTC');
        } catch (\Exception) {
            $zone = new \DateTimeZone('UTC');
        }

        $day = $startedAt->setTimezone($zone)->format('l j F Y');

        return <<<TXT
            # Today

            This conversation started on {$day} ({$zone->getName()}). It may have gone on since: call `system_datetime` when the exact date or the time matters.
            TXT;
    }
}
