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

namespace App\Command;

use App\Ai\AgentFactory;
use App\Ai\ConversationContext;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:ai:warmup',
    description: 'Send a tier\'s shared prompt prefix once so its cache is warm before the first user message',
)]
final readonly class WarmUpPromptCacheCommand
{
    public function __construct(
        private ConfiguredTiers $tiers,
        private AgentFactory $agents,
        private ConversationContext $conversationContext,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Agent tier to warm up (defaults to the configured default tier)')]
        ?string $tier = null,
    ): int {
        $resolved = $this->tiers->resolveAny($tier);

        // the real agent, so the prefix is the one a turn sends: system prompt, sections and tools.
        // Nothing user-specific is in it (no owner, no memory, no per-user setup), which is also why
        // only what every conversation shares is warmed
        $previous = $this->conversationContext->get();
        $this->conversationContext->set((new Conversation())->setModel($resolved->name));

        $startedAt = hrtime(true);

        try {
            $this->agents->agentFor($resolved)
                ->call(new MessageBag(Message::ofUser('.')), [...$resolved->options, 'stream' => false, 'max_tokens' => 1])
                ->getResult();
        } catch (\Throwable $e) {
            $io->error(\sprintf('The "%s" tier did not answer: %s', $resolved->name, $e->getMessage()));

            return Command::FAILURE;
        } finally {
            null === $previous ? $this->conversationContext->reset() : $this->conversationContext->set($previous);
        }

        $io->success(\sprintf('The "%s" tier (%s) is warm, in %.1f s.', $resolved->name, $resolved->model, (hrtime(true) - $startedAt) / 1e9));

        return Command::SUCCESS;
    }
}
