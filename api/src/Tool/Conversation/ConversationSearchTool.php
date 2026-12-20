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

namespace App\Tool\Conversation;

use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Enum\UserCapability;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('conversation_search', description: 'Search the user\'s past conversations by words of their title or messages; returns the conversation ids to read.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.conversation_search', 'lucide:messages-square', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::PERSONAL, subagent: false, temporary: false, capability: UserCapability::CONVERSATION_SEARCH)])]
final readonly class ConversationSearchTool
{
    public function __construct(private ConversationRecall $recall)
    {
    }

    /**
     * @param string $query words to look for; empty lists the most recent conversations
     */
    public function __invoke(string $query = ''): string
    {
        if (!$this->recall->mayRead()) {
            return ToolOutput::encode(['conversations' => [], 'note' => 'Conversations are private to the user and this model may not read them.']);
        }

        return ToolOutput::encode(['conversations' => $this->recall->search($query)]);
    }
}
