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

namespace App\Memory;

use App\Entity\ChatMessage;
use App\Schedule\TaskRunQuote;
use Symfony\AI\Platform\Message\Role;

/**
 * Renders chat rows the way both memory prompts expect them. Shared rather than duplicated: the
 * extraction prompt is calibrated against this exact shape, and two copies of it would drift.
 */
final readonly class TranscriptRenderer
{
    /**
     * @param list<ChatMessage> $messages
     * @param int|null          $maxCharsPerAssistantMessage null keeps both roles at the same cap
     */
    public function render(array $messages, int $maxCharsPerUserMessage, ?int $maxCharsPerAssistantMessage = null): string
    {
        $lines = [];
        foreach ($messages as $message) {
            $role = Role::User->value === $message->getRole() ? 'User' : 'Assistant';
            $cap = $this->capFor($message, $maxCharsPerUserMessage, $maxCharsPerAssistantMessage);
            $lines[] = "{$role} : ".mb_substr(TaskRunQuote::strip($message->getAttributedContent()), 0, $cap);
        }

        return implode("\n", $lines);
    }

    /**
     * What one message will actually contribute once rendered. A caller budgeting a window must go
     * through this rather than re-deriving it: a budget computed on a different rule than the
     * rendering is a budget that lies, and here it lies by marking ids consolidated whose content
     * was never served to the model.
     */
    public function lengthOf(ChatMessage $message, int $maxCharsPerUserMessage, ?int $maxCharsPerAssistantMessage = null): int
    {
        return min(
            mb_strlen(TaskRunQuote::strip($message->getAttributedContent())),
            $this->capFor($message, $maxCharsPerUserMessage, $maxCharsPerAssistantMessage),
        );
    }

    private function capFor(ChatMessage $message, int $userCap, ?int $assistantCap): int
    {
        return Role::User->value === $message->getRole() ? $userCap : ($assistantCap ?? $userCap);
    }
}
