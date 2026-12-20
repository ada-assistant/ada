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
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Platform\Message\Message;

/**
 * A CLI conversation runs on the system prompt the CLI sent when it started. It sets the system
 * message first (priority -20, ahead of the vendor processor at -30), and the vendor processor,
 * which skips a bag that already has one, leaves assistant.md to the web conversations.
 */
#[AsInputProcessor(priority: -20)]
final readonly class CliSystemPromptInputProcessor implements InputProcessorInterface
{
    public function __construct(
        private ConversationContext $conversationContext,
    ) {
    }

    public function processInput(Input $input): void
    {
        $conversation = $this->conversationContext->get();
        $prompt = $conversation?->isCli() ? trim((string) $conversation->getAgentPrompt()) : '';
        if ('' === $prompt) {
            return;
        }

        $bag = $input->getMessageBag();
        if (null !== $bag->getSystemMessage()) {
            return;
        }

        // in place: AssistantStreamer reads the bag it passed to the agent back as the turn's transcript
        $bag->prepend(Message::forSystem($prompt));
    }
}
