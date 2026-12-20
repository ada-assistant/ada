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
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('conversation_read', description: 'Read a past conversation of the user, by the id conversation_search returned, a page at a time.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.conversation_read', 'lucide:message-square-text', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::PERSONAL, subagent: false, bulkRead: true, temporary: false, capability: UserCapability::CONVERSATION_SEARCH)])]
final readonly class ConversationReadTool
{
    use ToolArgumentGuards;

    public function __construct(private ConversationRecall $recall)
    {
    }

    /**
     * @param string $id   the conversation id from conversation_search
     * @param int    $page 1 for the start; the answer says how many pages there are
     */
    public function __invoke(string $id, int $page = 1): string
    {
        $id = $this->requireString(trim($id), 'id');

        if (!$this->recall->mayRead()) {
            return ToolOutput::encode(['error' => 'Conversations are private to the user and this model may not read them.']);
        }

        // a malformed id, a foreign one and an unknown one all answer the same
        try {
            $conversation = $this->recall->page($id, $page);
        } catch (\InvalidArgumentException) {
            $conversation = null;
        }

        return ToolOutput::encode($conversation ?? ['error' => 'No conversation has this id. Use an id conversation_search returned.']);
    }
}
