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

namespace App\Ai\Round;

use App\Ai\Round\Attribute\AsRoundProcessor;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Thinking;

/**
 * Drops the reasoning a tool-calling turn carries twice. The generic bridge closes the open
 * reasoning block when the tool call starts, then emits the whole trace again at the end of the
 * stream, which the listener opens as a second block: replayed as is, every round would pay for the
 * trace twice.
 *
 * Priority -69: before ContextBudgetRoundProcessor (-70), so the budget weighs what is really sent.
 * Mutates the bag in place via MessageBag::replace(), never rebuilds it (see Round).
 */
#[AsRoundProcessor(priority: -69)]
final class DuplicateThinkingRoundProcessor implements RoundProcessorInterface
{
    public function process(Round $round): void
    {
        $bag = $round->getMessageBag();

        foreach ($bag->getMessages() as $message) {
            if (!$message instanceof AssistantMessage || !$message->hasThinking()) {
                continue;
            }

            $seen = [];
            $parts = [];
            foreach ($message->getContent() as $part) {
                if ($part instanceof Thinking) {
                    $key = $part->getContent()."\0".($part->getSignature() ?? '');
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                }
                $parts[] = $part;
            }

            if (\count($parts) !== \count($message->getContent())) {
                $bag->replace($message->getId(), new AssistantMessage(...$parts));
            }
        }
    }
}
