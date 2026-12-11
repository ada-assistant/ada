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

namespace App\Tool\Notification;

use App\Ai\ConversationContext;
use App\Enum\NotificationImportance;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Notification\NotificationDispatcher;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;

#[AsTool(
    'notify_user',
    description: 'Push a notification to the user, for something they should see outside the current chat.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.notify_user', 'lucide:bell', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, subagent: false, temporary: false)],
)]
final readonly class NotifyUserTool
{
    public function __construct(
        private ConversationContext $conversationContext,
        private NotificationDispatcher $dispatcher,
    ) {
    }

    /**
     * @param string $subject max 255 characters
     */
    public function __invoke(
        string $subject,
        ?string $content = null,
        #[Schema(enum: ['urgent', 'high', 'medium', 'low'])]
        string $importance = 'medium',
    ): string {
        $conversation = $this->conversationContext->requireConversation();
        $owner = $this->conversationContext->requireOwner();

        // scheduled runs already notify at the end; skip to avoid a double notification
        if ($conversation->isScheduled()) {
            return ToolOutput::encode([
                'notified' => false,
                'reason' => 'Notifications are disabled during scheduled task execution; the result is delivered automatically.',
            ]);
        }

        $importanceEnum = NotificationImportance::tryFrom(strtolower($importance));
        if (null === $importanceEnum) {
            throw new \InvalidArgumentException(\sprintf('Invalid importance "%s". Expected one of: %s.', $importance, implode(', ', array_column(NotificationImportance::cases(), 'value'))));
        }

        $this->dispatcher->notify(
            user: $owner,
            subject: $subject,
            content: $content,
            importance: $importanceEnum,
            url: '/chat/'.$conversation->getUuid(),
            conversation: $conversation,
        );

        return ToolOutput::encode([
            'notified' => true,
            'subject' => $subject,
            'importance' => $importanceEnum->value,
        ]);
    }
}
